<?php

declare(strict_types=1);

namespace Shipeasy\Rules;

use Shipeasy\Engine;
use Shipeasy\RequestOverrides;

/**
 * The rules data shared by the flags and experiments modules — and by nothing
 * else: the fetched `/sdk/flags` and `/sdk/experiments` blobs, the override
 * verify key they carry, and the request's verified DevTools overrides.
 *
 * Experiments evaluates targeting and holdout gates with the same evaluator
 * ({@see \Shipeasy\Eval_}) as flags, so it needs the flags blob too — but it
 * never loads the flags module's public API. Created by {@see Engine::rules()}
 * on the first call from either module; an errors-only or events-only engine
 * never loads this class.
 *
 * @internal
 */
final class Rules
{
    /** @var array<string, mixed>|null body of /sdk/flags */
    public ?array $flagsBlob = null;
    /** @var array<string, mixed>|null body of /sdk/experiments */
    public ?array $expsBlob = null;

    public function __construct(private readonly Engine $engine)
    {
    }

    /**
     * Install freshly fetched blobs. A null arg means "that blob was not
     * refreshed" (a 304, or not fetched) — keep the existing one.
     *
     * @param array<string, mixed>|null $flags
     * @param array<string, mixed>|null $exps
     */
    public function applyData(?array $flags, ?array $exps): void
    {
        if ($flags !== null) {
            $this->flagsBlob = $flags;
        }
        if ($exps !== null) {
            $this->expsBlob = $exps;
        }
    }

    /**
     * The project's override verify key + key id from the last /sdk/flags
     * response, or null when the platform did not serve them.
     *
     * @return array{0: string, 1: string}|null [encodedKey, keyId]
     */
    public function overrideKeyInfo(): ?array
    {
        $k = $this->flagsBlob['overrideKey'] ?? null;
        $id = $this->flagsBlob['overrideKeyId'] ?? null;
        return is_string($k) && $k !== '' && is_string($id) && $id !== '' ? [$k, $id] : null;
    }

    /**
     * The verified DevTools overrides for the current request, or null.
     *
     * @return array{gates: array<string, mixed>, configs: array<string, mixed>, exps: array<string, mixed>}|null
     */
    public function requestOverrides(): ?array
    {
        return RequestOverrides::current($this->engine);
    }
}
