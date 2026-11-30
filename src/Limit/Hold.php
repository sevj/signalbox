<?php

declare(strict_types=1);

namespace Signalbox\Limit;

/**
 * A call held back: by one of the client's limits, or because the partner asked to wait. It can go at retryAt.
 */
final readonly class Hold
{
    /**
     * @param string $reason worded for people: "loopline quota (60/minute)"
     * @param string $limit  the limit that held it ("minute"), or "partner" when the partner asked to wait
     */
    public function __construct(
        public \DateTimeImmutable $retryAt,
        public string $reason,
        public string $limit,
    ) {
    }
}
