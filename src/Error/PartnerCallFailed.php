<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Switchyard\Contracts\Failure\CategorizedFailure;

/**
 * A send to a partner that failed, told with the partner's own words:
 * "salesforce rejected POST /services/data/v61.0/sobjects/Contact (400 INVALID_EMAIL_ADDRESS): Email: invalid email address".
 *
 * Thrown as one of its subclasses, which also implement Symfony HttpClient's exception interfaces, so
 * existing catch blocks keep working.
 */
abstract class PartnerCallFailed extends \RuntimeException implements CategorizedFailure
{
    public function __construct(
        public readonly string $partner,
        public readonly Category $category,
        public readonly string $method,
        public readonly string $url,
        public readonly ?int $status,
        public readonly ?string $partnerMessage,
        public readonly ?string $partnerCode,
        public readonly int $attempts = 1,
        public readonly ?string $sendId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(self::describe($partner, $category, $method, $url, $status, $partnerMessage, $partnerCode), $status ?? 0, $previous);
    }

    /** True when sending the same content again will fail again (Fluxx stops retrying). */
    public function isBusinessFailure(): bool
    {
        return $this->category->isBusiness();
    }

    private static function describe(string $partner, Category $category, string $method, string $url, ?int $status, ?string $message, ?string $code): string
    {
        $path = parse_url($url, \PHP_URL_PATH);
        $text = \sprintf('%s %s %s %s', $partner, $category->verb(), $method, \is_string($path) && '' !== $path ? $path : $url);

        $detail = trim(($status ? (string) $status : '').' '.($code ?? ''));
        if ('' !== $detail) {
            $text .= ' ('.$detail.')';
        }

        return null !== $message ? $text.': '.$message : $text;
    }
}
