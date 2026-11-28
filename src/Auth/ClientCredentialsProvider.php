<?php

declare(strict_types=1);

namespace Signalbox\Auth;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OAuth2 client credentials: posts the client id and secret to the token endpoint.
 *
 * @internal
 */
final readonly class ClientCredentialsProvider implements TokenProviderInterface
{
    /**
     * @param list<string>          $scopes
     * @param array<string, string> $extra  more form fields (audience, resource…)
     */
    public function __construct(
        private string $tokenUrl,
        private string $clientId,
        private string $clientSecret,
        private array $scopes = [],
        private string $clientAuth = 'body',
        private array $extra = [],
        private string $tokenPath = 'access_token',
    ) {
    }

    public function fetch(HttpClientInterface $http): AccessToken
    {
        $body = ['grant_type' => 'client_credentials'] + $this->extra;
        if ([] !== $this->scopes) {
            $body['scope'] = implode(' ', $this->scopes);
        }

        $options = ['body' => $body, 'headers' => ['Accept' => 'application/json']];
        if ('basic' === $this->clientAuth) {
            $options['auth_basic'] = [$this->clientId, $this->clientSecret];
        } else {
            $body['client_id'] = $this->clientId;
            $body['client_secret'] = $this->clientSecret;
            $options['body'] = $body;
        }

        $data = $http->request('POST', $this->tokenUrl, $options)->toArray();

        $value = $data[$this->tokenPath] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw new \UnexpectedValueException(\sprintf('The token endpoint answered without "%s".', $this->tokenPath));
        }

        $expiresIn = $data['expires_in'] ?? null;
        $expiresAt = is_numeric($expiresIn) ? new \DateTimeImmutable('+'.(int) $expiresIn.' seconds') : null;

        return new AccessToken($value, $expiresAt);
    }
}
