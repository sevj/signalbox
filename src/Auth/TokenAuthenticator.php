<?php

declare(strict_types=1);

namespace Signalbox\Auth;

/**
 * Sends the partner's current token, renewed by the token manager.
 *
 * @internal
 */
final readonly class TokenAuthenticator implements AuthenticatorInterface
{
    private const string SENT = 'signalbox_token';

    /**
     * @param bool $customHeader the provider may send its token in another header than Authorization
     */
    public function __construct(private TokenManager $tokens, private bool $customHeader = false)
    {
    }

    public function authenticate(array $options): array
    {
        $own = CallerCredentials::in($options);
        if ($own && !$this->customHeader) {
            return $options;
        }

        $token = $this->tokens->current();
        if ($own && 'authorization' === strtolower($token->header)) {
            return $options;
        }

        $headers = \is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $headers[$token->header] = $token->headerValue();
        $options['headers'] = $headers;
        // Kept in user_data so the 401 handler drops the token the partner refused, not a fresher one
        // another worker stored meanwhile. A caller's own non-array user_data is left alone.
        $userData = $options['user_data'] ?? null;
        if (null === $userData || \is_array($userData)) {
            $options['user_data'] = [self::SENT => $token->value] + ($userData ?? []);
        }

        return $options;
    }

    public function invalidate(array $sentOptions): bool
    {
        $userData = $sentOptions['user_data'] ?? null;
        $sent = \is_array($userData) && \is_string($userData[self::SENT] ?? null) ? $userData[self::SENT] : null;
        $this->tokens->drop($sent);

        return true;
    }
}
