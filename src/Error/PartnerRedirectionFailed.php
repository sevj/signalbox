<?php

declare(strict_types=1);

namespace Signalbox\Error;

use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;

/**
 * A redirection that was not followed.
 */
final class PartnerRedirectionFailed extends PartnerResponseFailed implements RedirectionExceptionInterface
{
}
