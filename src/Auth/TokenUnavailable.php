<?php

declare(strict_types=1);

namespace Signalbox\Auth;

/**
 * No token can be sent: the token endpoint failed a moment ago and no cached token still works.
 */
final class TokenUnavailable extends \RuntimeException
{
}
