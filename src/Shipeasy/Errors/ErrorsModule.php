<?php

declare(strict_types=1);

namespace Shipeasy\Errors;

use Shipeasy\ControlFlowChain;
use Shipeasy\Engine;
use Shipeasy\Logger;
use Shipeasy\Module;
use Shipeasy\Modules;
use Shipeasy\See;
use Shipeasy\SeeChain;
use Shipeasy\SeeContext;
use Shipeasy\SeeLimiter;
use Shipeasy\Violation;

/**
 * The errors module: the `see()` family — `see()`, `seeViolation()`,
 * `controlFlowException()` — reported over the shared `/collect` transport.
 * Fetches nothing.
 *
 * ```php
 * Shipeasy\configure($key, null, ['modules' => [Shipeasy\Errors\ErrorsModule::class]]);
 * Shipeasy\see($e)->causesThe('checkout')->to('use cached prices');
 * ```
 *
 * The wire event ({@see See}), its spam guard ({@see SeeLimiter}) and the
 * ambient request context ({@see SeeContext}, `addExtras()`) stay in core —
 * the SDK's own internal error reporting builds the same event. The fluent
 * chains are this module.
 */
final class ErrorsModule implements Module
{
    /** Per-process spam guard for see() reports. */
    private SeeLimiter $limiter;

    public static function moduleName(): string
    {
        return Modules::ERRORS;
    }

    public function __construct(private readonly Engine $engine)
    {
        $this->limiter = new SeeLimiter();
    }

    public function see(mixed $problem): SeeChain
    {
        try {
            return new SeeChain($problem, $this->dispatch(...));
        } catch (\Throwable $e) {
            // Error reporting must never raise into the caller.
            Logger::warn('see(): could not build report chain — ' . $e->getMessage());
            return new SeeChain($problem, static function (): void {
            });
        }
    }

    public function seeViolation(string $name): SeeChain
    {
        try {
            return new SeeChain(new Violation($name), $this->dispatch(...));
        } catch (\Throwable $e) {
            Logger::warn('seeViolation(): could not build report chain — ' . $e->getMessage());
            return new SeeChain(new Violation($name), static function (): void {
            });
        }
    }

    public function controlFlowException(\Throwable $err): ControlFlowChain
    {
        return new ControlFlowChain($err);
    }

    /**
     * Build the wire event and fire-and-forget POST it to /collect. No-op
     * offline / in test mode. Spam-guarded. Never raises into caller code.
     *
     * @param array<string, mixed>|null $extras
     */
    private function dispatch(mixed $problem, string $subject, string $outcome, ?array $extras): void
    {
        if ($this->engine->isLocalOnly()) {
            return; // test/offline never sends events
        }
        try {
            $safeExtras = $extras !== null ? $this->engine->stripPrivate($extras) : null;
            $ev = See::buildEvent(
                $problem,
                $subject,
                $outcome,
                $safeExtras,
                'server',
                Engine::VERSION,
                $this->engine->env(),
                SeeContext::correlationId()
            );
            if (!$this->limiter->shouldSend($ev)) {
                return;
            }
            $this->engine->collect($ev);
        } catch (\Throwable $e) {
            Logger::warn('see(): report dropped — ' . $e->getMessage());
        }
    }
}
