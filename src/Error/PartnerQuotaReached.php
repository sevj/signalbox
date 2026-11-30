<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Switchyard\Contracts\Failure\RetryLaterFailure;

/**
 * A call held back before it was sent: one of the client's limits is reached, or the partner asked to wait. The
 * partner was not called. Fluxx waits until retryAt() instead of retrying.
 */
final class PartnerQuotaReached extends PartnerCallFailed implements RetryLaterFailure
{
    use WaitsUntil;
}
