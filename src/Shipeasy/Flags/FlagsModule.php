<?php

declare(strict_types=1);

namespace Shipeasy\Flags;

use Shipeasy\Engine;
use Shipeasy\Eval_;
use Shipeasy\FlagDetail;
use Shipeasy\InternalReport;
use Shipeasy\Logger;
use Shipeasy\Module;
use Shipeasy\Modules;
use Shipeasy\Rules\Rules;

/**
 * The flags module: feature flags (gates), dynamic configs, kill switches and
 * their local overrides. Fetches `/sdk/flags`.
 *
 * ```php
 * Shipeasy\configure($key, null, ['modules' => [Shipeasy\Flags\FlagsModule::class]]);
 * $client = new Shipeasy\Client($user);
 * $client->getFlag('new_checkout');
 * ```
 *
 * Reads go through `Client` (getFlag / getFlagDetail / getConfig /
 * getKillswitch); this class is the module entry point and its state. Loads
 * the shared rules evaluator, never the experiments, events, errors, i18n or
 * bug-report code.
 */
final class FlagsModule implements Module
{
    private Rules $rules;

    /** @var array<string, bool> */
    private array $flagOverrides = [];
    /** @var array<string, mixed> */
    private array $configOverrides = [];

    public static function moduleName(): string
    {
        return Modules::FLAGS;
    }

    public function __construct(private readonly Engine $engine)
    {
        $this->rules = $engine->rules();
    }

    public function overrideFlag(string $name, bool $value): void
    {
        $this->flagOverrides[$name] = $value;
    }

    public function overrideConfig(string $name, mixed $value): void
    {
        $this->configOverrides[$name] = $value;
    }

    public function clearOverrides(): void
    {
        $this->flagOverrides = [];
        $this->configOverrides = [];
    }

    /**
     * Evaluate a flag, returning $default ONLY when the flag cannot be
     * evaluated (CLIENT_NOT_READY / FLAG_NOT_FOUND). A flag that evaluates to
     * false returns false, not the default.
     *
     * @param array<string, mixed> $user
     */
    public function getFlag(string $name, array $user, bool $default = false): bool
    {
        try {
            $d = $this->getFlagDetail($name, $user);
            if ($d->reason === FlagDetail::CLIENT_NOT_READY || $d->reason === FlagDetail::FLAG_NOT_FOUND) {
                return $default;
            }
            return $d->value;
        } catch (\Throwable $e) {
            // A runtime read must never throw into the caller.
            Logger::error("getFlag('$name'): unexpected error, returning default — " . $e->getMessage());
            InternalReport::report('getFlag', $e);
            return $default;
        }
    }

    /**
     * Evaluate a flag and report why it resolved that way. The "gate"
     * telemetry beacon fires exactly once per call (steps 2–5), never for a
     * local override.
     *
     * @param array<string, mixed> $user
     */
    public function getFlagDetail(string $name, array $user): FlagDetail
    {
        try {
            // 1. Programmatic override.
            if (array_key_exists($name, $this->flagOverrides)) {
                return new FlagDetail($this->flagOverrides[$name], FlagDetail::OVERRIDE);
            }
            // 1b. Signed DevTools cookie override (request-scoped), below programmatic.
            $ov = $this->rules->requestOverrides();
            if ($ov !== null && array_key_exists($name, $ov['gates']) && is_bool($ov['gates'][$name])) {
                return new FlagDetail($ov['gates'][$name], FlagDetail::OVERRIDE);
            }

            $this->engine->telemetry()->emit('gate', $name);

            // 2. Not initialized — the blob was never fetched.
            if (!$this->engine->isInitialized()) {
                return new FlagDetail(false, FlagDetail::CLIENT_NOT_READY);
            }

            // 3. Gate not present in the blob.
            $gate = $this->rules->flagsBlob['gates'][$name] ?? null;
            if ($gate === null) {
                return new FlagDetail(false, FlagDetail::FLAG_NOT_FOUND);
            }

            // 4. Gate present but disabled (mirrors evalGate's `enabled` read).
            $enabled = ($gate['enabled'] ?? null) === true || ($gate['enabled'] ?? null) === 1;
            if (!$enabled) {
                return new FlagDetail(false, FlagDetail::OFF);
            }

            // 5. Run the canonical eval; reason follows the result.
            $value = Eval_::evalGate($gate, Engine::withBoundAnonId($user));
            return new FlagDetail($value, $value ? FlagDetail::RULE_MATCH : FlagDetail::DEFAULT);
        } catch (\Throwable $e) {
            Logger::error("getFlagDetail('$name'): unexpected error, treating as unevaluable — " . $e->getMessage());
            InternalReport::report('getFlagDetail', $e);
            return new FlagDetail(false, FlagDetail::CLIENT_NOT_READY);
        }
    }

    /** Read a dynamic config value; $default when the key is absent. */
    public function getConfig(string $name, mixed $default = null): mixed
    {
        try {
            if (array_key_exists($name, $this->configOverrides)) {
                return $this->configOverrides[$name];
            }
            $ov = $this->rules->requestOverrides();
            if ($ov !== null && array_key_exists($name, $ov['configs'])) {
                return $ov['configs'][$name];
            }
            $this->engine->telemetry()->emit('config', $name);
            $configs = $this->rules->flagsBlob['configs'] ?? null;
            if (!isset($configs[$name]) || !array_key_exists('value', $configs[$name])) {
                return $default;
            }
            return $configs[$name]['value'];
        } catch (\Throwable $e) {
            Logger::error("getConfig('$name'): unexpected error, returning default — " . $e->getMessage());
            InternalReport::report('getConfig', $e);
            return $default;
        }
    }

    /**
     * A kill switch's state: top-level `killed`, or — with $switchKey — the
     * named per-key switch (falling back to `killed` when absent). False when
     * the kill switch is unknown or the engine is not initialized.
     */
    public function getKillswitch(string $name, ?string $switchKey = null): bool
    {
        try {
            if ($switchKey === null) {
                // Signed DevTools override: gates cover kill switches (whole-switch read only).
                $ov = $this->rules->requestOverrides();
                if ($ov !== null && array_key_exists($name, $ov['gates']) && is_bool($ov['gates'][$name])) {
                    return $ov['gates'][$name];
                }
            }
            if (!$this->engine->isInitialized()) {
                return false;
            }
            $entry = $this->rules->flagsBlob['killswitches'][$name] ?? null;
            if (!is_array($entry)) {
                return false;
            }
            if ($switchKey !== null && is_array($entry['switches'] ?? null)
                && array_key_exists($switchKey, $entry['switches'])) {
                return (bool) $entry['switches'][$switchKey];
            }
            return (bool) ($entry['killed'] ?? false);
        } catch (\Throwable $e) {
            Logger::error("getKillswitch('$name'): unexpected error, treating as not killed — " . $e->getMessage());
            InternalReport::report('getKillswitch', $e);
            return false;
        }
    }

    /**
     * The flags half of the SSR bootstrap payload: every loaded gate and
     * config for $user, local overrides winning. No telemetry.
     *
     * @param array<string, mixed> $user already carries the request's anon id
     * @return array{flags: array<string, bool>, configs: array<string, mixed>}
     */
    public function evaluate(array $user): array
    {
        $flags = [];
        foreach (($this->rules->flagsBlob['gates'] ?? []) as $name => $gate) {
            $flags[$name] = array_key_exists($name, $this->flagOverrides)
                ? $this->flagOverrides[$name]
                : Eval_::evalGate($gate, $user);
        }
        $configs = [];
        foreach (($this->rules->flagsBlob['configs'] ?? []) as $name => $entry) {
            $configs[$name] = array_key_exists($name, $this->configOverrides)
                ? $this->configOverrides[$name]
                : ($entry['value'] ?? null);
        }
        return ['flags' => $flags, 'configs' => $configs];
    }
}
