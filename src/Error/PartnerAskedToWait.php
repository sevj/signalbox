<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Switchyard\Contracts\Failure\RetryLaterFailure;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

/**
 * The partner answered 429 and said when to come back (Retry-After or its rate limit headers): the client is
 * blocked until then, and Fluxx waits instead of retrying.
 */
final class PartnerAskedToWait extends PartnerResponseFailed implements ClientExceptionInterface, RetryLaterFailure
{
    use WaitsUntil;
}
