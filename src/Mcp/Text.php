<?php

declare(strict_types=1);

namespace Signalbox\Mcp;

/**
 * The board's rows hold mixed values read from the database: the tools write them as text.
 *
 * @internal
 */
final class Text
{
    public static function of(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_int($value), \is_float($value) => (string) $value,
            \is_bool($value) => $value ? 'yes' : 'no',
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            default => '',
        };
    }

    public static function time(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format(\DATE_ATOM) : null;
    }
}
