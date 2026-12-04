<?php

declare(strict_types=1);

namespace Signalbox\Auth;

/**
 * Credentials that do not change: an API key in a header or the query, a bearer token, basic auth.
 *
 * @internal
 */
final readonly class StaticAuthenticator implements AuthenticatorInterface
{
    private function __construct(
        private string $kind,
        private string $name,
        private string $value,
    ) {
    }

    public static function apiKey(string $name, string $value, string $in = 'header'): self
    {
        return new self('query' === $in ? 'query' : 'header', $name, $value);
    }

    public static function bearer(string $token): self
    {
        return new self('header', 'Authorization', 'Bearer '.$token);
    }

    public static function basic(string $username, string $password): self
    {
        return new self('header', 'Authorization', 'Basic '.base64_encode($username.':'.$password));
    }

    public function authenticate(array $options): array
    {
        if ('query' === $this->kind) {
            $query = \is_array($options['query'] ?? null) ? $options['query'] : [];
            $query[$this->name] = $this->value;
            $options['query'] = $query;

            return $options;
        }

        if ('authorization' === strtolower($this->name) && CallerCredentials::in($options)) {
            return $options;
        }

        $headers = \is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $headers[$this->name] = $this->value;
        $options['headers'] = $headers;

        return $options;
    }

    public function invalidate(array $sentOptions): bool
    {
        return false;
    }
}
