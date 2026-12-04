<?php

declare(strict_types=1);

namespace Signalbox\Auth;

/**
 * Adds a partner's credentials to a request.
 *
 * @internal
 */
interface AuthenticatorInterface
{
    /**
     * @param array<string, mixed> $options HttpClient options
     *
     * @return array<string, mixed> the options with the credentials, unchanged when the call carries its own
     */
    public function authenticate(array $options): array;

    /**
     * Called on a 401 from the partner with the options that were sent. Returns true when sending
     * again with fresh credentials may succeed (a token was dropped), false for static credentials.
     *
     * @param array<string, mixed> $sentOptions
     */
    public function invalidate(array $sentOptions): bool;
}
