<?php

declare(strict_types=1);

namespace Signalbox\Error;

/**
 * When a call held back, or refused for a while, can go again (switchyard-contracts' RetryLaterFailure).
 */
trait WaitsUntil
{
    private \DateTimeImmutable $retryAt;
    private string $reason;

    public function waitUntil(\DateTimeImmutable $retryAt, string $reason): static
    {
        $this->retryAt = $retryAt;
        $this->reason = $reason;

        return $this;
    }

    public function retryAt(): \DateTimeImmutable
    {
        return $this->retryAt;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
