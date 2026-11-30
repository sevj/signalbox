<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Switchyard\Contracts\Failure\RetryLaterFailure;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

/**
 * The partner answered 503 with a Retry-After: it is busy until then. The client is blocked until that time, and
 * Fluxx waits instead of retrying.
 */
final class PartnerBusy extends PartnerResponseFailed implements ServerExceptionInterface, RetryLaterFailure
{
    use WaitsUntil;
}
