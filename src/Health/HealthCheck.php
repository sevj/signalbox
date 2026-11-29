<?php

declare(strict_types=1);

namespace Signalbox\Health;

/**
 * @internal
 */
final readonly class HealthCheck
{
    public const string OK = 'ok';
    public const string INFO = 'info';
    public const string WARNING = 'warning';
    public const string CRITICAL = 'critical';

    /**
     * @param array<string, string|int> $parameters translation parameters of the detail
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $status,
        public string $detail,
        public array $parameters = [],
        public ?string $partner = null,
    ) {
    }

    public function severity(): int
    {
        return match ($this->status) {
            self::CRITICAL => 3,
            self::WARNING => 2,
            self::INFO => 1,
            default => 0,
        };
    }
}
