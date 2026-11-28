<?php

declare(strict_types=1);

namespace Signalbox\Auth;

/**
 * A token obtained from a partner, and how to send it.
 */
final readonly class AccessToken
{
    public function __construct(
        public string $value,
        public ?\DateTimeImmutable $expiresAt = null,
        public string $header = 'Authorization',
        public string $format = 'Bearer %s',
    ) {
    }

    public function headerValue(): string
    {
        return \sprintf($this->format, $this->value);
    }
}
