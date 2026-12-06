<?php

declare(strict_types=1);

namespace Signalbox\Http;

/**
 * What the transport knows about one call while its response streams in.
 *
 * @internal
 */
final class Call
{
    public int $attempts = 1;
    public ?string $requestId = null;
    public bool $capture = false;
    public string $body = '';
    public bool $done = false;
    public ?string $renewError = null;
    public ?string $cause = null;
    public ?string $work = null;
    public ?string $origin = null;

    /** @var array<string, string> */
    public array $tags = [];

    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly int|float $startedAt,
    ) {
    }
}
