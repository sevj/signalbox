<?php

declare(strict_types=1);

namespace Signalbox\Auth;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * How to obtain a new token from a partner (a login endpoint, a signed request…). Caching, renewal
 * before expiry, the lock between workers, the replay after a 401 and the log come from Signalbox.
 */
interface TokenProviderInterface
{
    /**
     * Fetches a new token. Called under the partner's lock. $http is the partner's client without
     * authentication, so the login call is logged like any other.
     */
    public function fetch(HttpClientInterface $http): AccessToken;
}
