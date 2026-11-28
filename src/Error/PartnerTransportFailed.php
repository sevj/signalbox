<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The partner could not be reached (DNS, connection, TLS, timeout), or its credentials could not be
 * obtained before sending.
 */
final class PartnerTransportFailed extends PartnerCallFailed implements TransportExceptionInterface
{
}
