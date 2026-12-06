<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Signalbox\Error\Category;

/**
 * One thing the application sent out, as logged: in V1 an HTTP call to a partner.
 */
final readonly class Send
{
    /** The error code of a send held back before it was sent: by a client's limit, or a partner that asked to wait. */
    public const string HELD = 'held';

    /**
     * @param array<string, string> $tags
     * @param string|null           $work   the unit of work the cause belongs to (the run of a Fluxx step), the cause itself
     *                                      when its product names none
     * @param string|null           $origin the declared end the cause belongs to (the workflow of a Fluxx step), when its
     *                                      product names one
     */
    public function __construct(
        public string $id,
        public string $partner,
        public string $channel,
        public string $method,
        public string $url,
        public string $endpoint,
        public ?int $status,
        public ?Category $category,
        public ?string $errorCode,
        public ?string $errorMessage,
        public int $durationMs,
        public int $attempts,
        public ?string $requestId,
        public \DateTimeImmutable $sentAt,
        public ?string $cause = null,
        public array $tags = [],
        public ?string $bodyExcerpt = null,
        public ?string $work = null,
        public ?string $origin = null,
    ) {
    }

    /**
     * Held back by one of the client's limits, or because the partner asked to wait: never sent.
     */
    public function held(): bool
    {
        return Category::Quota === $this->category && self::HELD === $this->errorCode;
    }

    public function failed(): bool
    {
        return null !== $this->category;
    }
}
