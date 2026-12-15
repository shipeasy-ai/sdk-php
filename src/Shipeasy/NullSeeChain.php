<?php

declare(strict_types=1);

namespace Shipeasy;

/**
 * The inert report chain: every call is accepted, nothing is reported.
 * Returned by see() / seeViolation() before configure() and when the errors
 * module is not configured — so a catch block never breaks either way.
 */
final class NullSeeChain implements SeeChainInterface
{
    public function causesThe(string $subject): self
    {
        return $this;
    }

    public function extras(array $extras): self
    {
        return $this;
    }

    public function to(string $outcome, ?array $extras = null): self
    {
        return $this;
    }
}
