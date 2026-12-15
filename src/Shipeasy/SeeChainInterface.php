<?php

declare(strict_types=1);

namespace Shipeasy;

/**
 * What see() / seeViolation() return: the fluent report chain. The errors
 * module answers with a real {@see SeeChain}; without it, core hands back a
 * {@see NullSeeChain} that accepts the same calls and sends nothing.
 */
interface SeeChainInterface
{
    public function causesThe(string $subject): SeeChainInterface;

    /** @param array<string, mixed> $extras */
    public function extras(array $extras): SeeChainInterface;

    /** @param array<string, mixed>|null $extras */
    public function to(string $outcome, ?array $extras = null): SeeChainInterface;
}
