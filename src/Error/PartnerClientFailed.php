<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

/**
 * A 4xx from the partner.
 */
final class PartnerClientFailed extends PartnerResponseFailed implements ClientExceptionInterface
{
}
