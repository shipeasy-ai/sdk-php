<?php

declare(strict_types=1);

namespace Shipeasy\Experiments;

use Shipeasy\Assignment;
use Shipeasy\Engine;
use Shipeasy\Eval_;
use Shipeasy\ExperimentResult;
use Shipeasy\InternalReport;
use Shipeasy\Logger;
use Shipeasy\Module;
use Shipeasy\Modules;
use Shipeasy\Rules\Rules;

/**
 * The experiments module: universes, `universe($name)->assign()`, exposures,
 * experiment overrides and sticky bucketing. Fetches `/sdk/experiments` and
 * `/sdk/flags` (targeting and holdout gates are evaluated with the shared
 * rules evaluator) — but never loads the flags module.
 *
 * ```php
 * Shipeasy\configure($key, null, ['modules' => [Shipeasy\Experiments\ExperimentsModule::class]]);
 * $a = (new Shipeasy\Client($user))->universe('checkout')->assign();
 * ```
 */
final class ExperimentsModule implements Module
{
    private Rules $rules;

    /** @var array<string, array{group: string, params: mixed}> */
    private array $experimentOverrides = [];

    /**
     * Per-process exposure dedup set (bounded; cleared at ~5000 entries), keyed
     * `uid:experiment:group`.
     *
     * @var array<string, bool>
     */
    private array $exposureSeen = [];

    public static function moduleName(): string
    {
        return Modules::EXPERIMENTS;
    }

    public function __construct(private readonly Engine $engine)
    {
        $this->rules = $engine->rules();
    }

    public function overrideExperiment(string $name, string $group, mixed $params): void
    {
        $this->experimentOverrides[$name] = ['group' => $group, 'params' => $params];
    }

    public function clearOverrides(): void
    {
        $this->experimentOverrides = [];
    }

    /**
     * Assign $user within $universeName — at most one experiment, a single
     * deduped exposure on the first param read when enrolled. Never throws.
     *
     * @param array<string, mixed> $user
     */
    public function assignUniverse(string $universeName, array $user): Assignment
    {
        try {
            $this->engine->telemetry()->emit('experiment', $universeName);
            $user = Engine::withBoundAnonId($user);
            $expsBlob = $this->rules->expsBlob;
            $universe = $expsBlob['universes'][$universeName] ?? null;
            $paramDefaults = Eval_::paramDefaultsFromSchema(
                is_array($universe) ? ($universe['param_schema'] ?? null) : null
            );
            $notEnrolled = fn (): Assignment => new Assignment(null, null, $paramDefaults ?? []);
            if (!is_array($expsBlob)) {
                return $notEnrolled();
            }

            // Candidate running experiments in this universe. Deterministic order:
            // pool-slice offset asc (slices are disjoint so ≤1 matches under
            // pooling), then name.
            $candidates = [];
            foreach (($expsBlob['experiments'] ?? []) as $name => $exp) {
                if (!is_array($exp)) continue;
                if (($exp['universe'] ?? null) !== $universeName) continue;
                if (($exp['status'] ?? null) !== 'running') continue;
                $candidates[] = [(string) $name, $exp];
            }
            usort($candidates, function (array $a, array $b): int {
                $offA = (int) ($a[1]['poolOffsetBp'] ?? 0);
                $offB = (int) ($b[1]['poolOffsetBp'] ?? 0);
                return $offA <=> $offB ?: strcmp($a[0], $b[0]);
            });

            foreach ($candidates as [$name, $exp]) {
                $r = $this->evalExperimentByName($name, $exp, $user);
                if ($r->inExperiment) {
                    $params = is_array($r->params) ? $r->params : [];
                    $group = $r->group;
                    // On-read exposure: deferred to the first param read.
                    return new Assignment(
                        $name,
                        $group,
                        $params,
                        function () use ($user, $name, $group): void {
                            $this->postExposure($user, $name, $group);
                        },
                    );
                }
            }
            return $notEnrolled();
        } catch (\Throwable $e) {
            // A user-supplied StickyBucketStore or a malformed blob must never
            // throw an assignment into the caller.
            Logger::error("assignUniverse('$universeName'): unexpected error, returning not-enrolled — " . $e->getMessage());
            InternalReport::report('assignUniverse', $e);
            return new Assignment(null, null, []);
        }
    }

    /**
     * The experiments half of the SSR bootstrap payload.
     *
     * @param array<string, mixed> $user already carries the request's anon id
     * @return array{experiments: array<string, mixed>, universes: array<string, mixed>}
     */
    public function evaluate(array $user): array
    {
        $expsBlob = $this->rules->expsBlob;
        $universes = [];
        $experiments = [];
        foreach (($expsBlob['experiments'] ?? []) as $name => $exp) {
            $uniName = is_array($exp) ? ($exp['universe'] ?? null) : null;
            if (is_string($uniName) && !array_key_exists($uniName, $universes)) {
                $universe = $expsBlob['universes'][$uniName] ?? null;
                $defaults = Eval_::paramDefaultsFromSchema(
                    is_array($universe) ? ($universe['param_schema'] ?? null) : null
                );
                $universes[$uniName] = ['defaults' => (object) ($defaults ?? [])];
            }
            $r = $this->evalExperimentByName($name, is_array($exp) ? $exp : null, $user);
            $entry = [
                'inExperiment' => $r->inExperiment,
                'group' => $r->group,
                'params' => $r->inExperiment ? (is_array($r->params) ? $r->params : []) : ($r->params ?? []),
            ];
            if (is_string($uniName)) {
                $entry['universe'] = $uniName;
            }
            $experiments[$name] = $entry;
        }
        return ['experiments' => $experiments, 'universes' => $universes];
    }

    /**
     * Evaluate one experiment by name — override → signed DevTools override →
     * full classify pipeline (targeting → universe holdout → holdout gate →
     * sticky → allocation → group).
     *
     * @param array<string, mixed>|null $exp
     * @param array<string, mixed> $user
     */
    private function evalExperimentByName(string $name, ?array $exp, array $user): ExperimentResult
    {
        $expsBlob = $this->rules->expsBlob;
        if (isset($this->experimentOverrides[$name])) {
            $o = $this->experimentOverrides[$name];
            return new ExperimentResult(true, $o['group'], Eval_::mergeParams($this->paramDefaults($exp), $o['params']));
        }
        // Signed DevTools cookie override: force the group, params from the blob's variant.
        $ov = $this->rules->requestOverrides();
        if ($ov !== null && isset($ov['exps'][$name]) && is_string($ov['exps'][$name])) {
            $group = $ov['exps'][$name];
            $variantParams = null;
            foreach ((is_array($exp) ? ($exp['groups'] ?? []) : []) as $g) {
                if (is_array($g) && (string) ($g['name'] ?? '') === $group) {
                    $variantParams = $g['params'] ?? null;
                    break;
                }
            }
            return new ExperimentResult(true, $group, Eval_::mergeParams($this->paramDefaults($exp), $variantParams));
        }
        return Eval_::evalExperiment(
            $exp,
            $this->rules->flagsBlob,
            $expsBlob,
            $user,
            $this->engine->stickyStore(),
            $name
        );
    }

    /** @param array<string, mixed>|null $exp */
    private function paramDefaults(?array $exp): ?array
    {
        $universeName = is_array($exp) ? ($exp['universe'] ?? null) : null;
        $universe = is_string($universeName) ? ($this->rules->expsBlob['universes'][$universeName] ?? null) : null;
        return Eval_::paramDefaultsFromSchema(is_array($universe) ? ($universe['param_schema'] ?? null) : null);
    }

    /**
     * POST a single exposure for an enrolled ($user, $experiment, $group),
     * deduped per process. Fire-and-forget; no-op offline / in test mode.
     *
     * @param array<string, mixed> $user
     */
    private function postExposure(array $user, string $experiment, string $group): void
    {
        try {
            if ($this->engine->isLocalOnly()) return; // test/offline never sends events
            $uid = (string) ($user['user_id'] ?? $user['anonymous_id'] ?? '');
            $dedupKey = "$uid:$experiment:$group";
            if (isset($this->exposureSeen[$dedupKey])) return;
            if (count($this->exposureSeen) > 5000) $this->exposureSeen = [];
            $this->exposureSeen[$dedupKey] = true;
            $event = [
                'type' => 'exposure',
                'experiment' => $experiment,
                'group' => $group,
                'ts' => (int) (microtime(true) * 1000),
            ];
            if (isset($user['user_id']) && $user['user_id'] !== '') {
                $event['user_id'] = (string) $user['user_id'];
            }
            if (isset($user['anonymous_id']) && $user['anonymous_id'] !== '') {
                $event['anonymous_id'] = (string) $user['anonymous_id'];
            }
            $this->engine->collect($event);
        } catch (\Throwable $e) {
            Logger::warn("postExposure('$experiment'): exposure dropped — " . $e->getMessage());
        }
    }
}
