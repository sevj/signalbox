<?php

declare(strict_types=1);

namespace Signalbox\Error;

/**
 * Why a send failed (design section 6.1).
 */
enum Category: string
{
    /** DNS, connection refused, TLS, timeout. */
    case Network = 'network';
    /** 401 after the replay, 403, token endpoint refused. */
    case Auth = 'auth';
    /** 429. */
    case Quota = 'quota';
    /** 5xx. */
    case PartnerFailure = 'partner_failure';
    /** Other 4xx: the partner refused the content. */
    case Rejected = 'rejected';
    /** A success the caller could not use, reported by the caller, or a redirection not followed. */
    case UnexpectedResponse = 'unexpected_response';

    public static function fromStatus(int $status): ?self
    {
        return match (true) {
            $status < 300 => null,
            $status < 400 => self::UnexpectedResponse,
            401 === $status, 403 === $status => self::Auth,
            429 === $status => self::Quota,
            $status < 500 => self::Rejected,
            default => self::PartnerFailure,
        };
    }

    /** A business failure: sending the same content again will fail again. */
    public function isBusiness(): bool
    {
        return self::Rejected === $this;
    }

    public function verb(): string
    {
        return match ($this) {
            self::Network => 'could not be reached for',
            self::Auth => 'refused the credentials for',
            self::Quota => 'throttled',
            self::PartnerFailure => 'failed on',
            self::Rejected => 'rejected',
            self::UnexpectedResponse => 'answered unexpectedly to',
        };
    }
}
