<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

/**
 * A 5xx from the partner.
 */
final class PartnerServerFailed extends PartnerResponseFailed implements ServerExceptionInterface
{
}
