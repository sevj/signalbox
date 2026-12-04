<?php

declare(strict_types=1);

namespace Signalbox\Http;

use Psr\Cache\CacheItemPoolInterface;
use Signalbox\Auth\AuthenticatorInterface;
use Signalbox\Auth\ClientCredentialsProvider;
use Signalbox\Auth\StaticAuthenticator;
use Signalbox\Auth\TokenAuthenticator;
use Signalbox\Auth\TokenManager;
use Signalbox\Auth\TokenProviderInterface;
use Signalbox\Context\CurrentCause;
use Signalbox\Context\SendContext;
use Signalbox\Error\ErrorExtractor;
use Signalbox\Limit\ClientLimits;
use Signalbox\Log\Redactor;
use Signalbox\Log\SendLogInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds a partner's client from its configuration.
 *
 * @internal
 */
final class PartnerClientFactory
{
    /** @var array<string, TokenManager> */
    private array $tokens = [];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly SendLogInterface $log,
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory $locks,
        private readonly ?SendContext $context = null,
        private readonly ?CurrentCause $cause = null,
        private readonly ?ClientLimits $limits = null,
    ) {
    }

    /**
     * @param array{base_uri: string, timeout: float|null, headers: array<string, string>, request_id_header: string|null, paths?: list<string>, expected_statuses?: list<int>, auth: array<string, mixed>, errors: array{message: list<string>, code: list<string>}, log: array{bodies: string, redact: list<string>}} $config
     */
    public function create(string $partner, array $config, ?TokenProviderInterface $provider = null): PartnerHttpClient
    {
        $options = ['base_uri' => $config['base_uri'], 'headers' => $config['headers']];
        if (null !== $config['timeout']) {
            $options['timeout'] = $config['timeout'];
        }
        $base = $this->http->withOptions($options);

        $errors = new ErrorExtractor($config['errors']['message'], $config['errors']['code']);
        $redactor = new Redactor([...Redactor::DEFAULT_PATTERNS, ...$config['log']['redact']], $config['paths'] ?? []);
        $transport = fn (?AuthenticatorInterface $auth, ?string $cause = null): PartnerHttpClient => new PartnerHttpClient(
            new PartnerTransport($base, $partner, $this->log, $errors, $redactor, $auth, $config['log']['bodies'], $config['request_id_header'], $this->context, $this->cause, $cause, $config['base_uri'], $this->limits, null === $cause ? $config['expected_statuses'] ?? [] : []),
            $partner,
        );

        // Token requests go through a client without credentials, logged with their own cause.
        return $transport($this->authenticator($partner, $config['auth'], $provider, $transport(null, self::tokenCause($partner))));
    }

    public static function tokenCause(string $partner): string
    {
        return 'signalbox:token:'.$partner;
    }

    /**
     * The token manager of a partner whose client was created, for the screens and health checks.
     */
    public function tokens(string $partner): ?TokenManager
    {
        return $this->tokens[$partner] ?? null;
    }

    /**
     * @param array<string, mixed> $auth
     */
    private function authenticator(string $partner, array $auth, ?TokenProviderInterface $provider, PartnerHttpClient $plain): ?AuthenticatorInterface
    {
        $string = static fn (string $key, string $default = ''): string => \is_scalar($auth[$key] ?? null) && '' !== (string) $auth[$key] ? (string) $auth[$key] : $default;

        switch ($auth['type'] ?? 'none') {
            case 'api_key':
                return StaticAuthenticator::apiKey($string('name', 'X-Api-Key'), $string('value'), $string('in', 'header'));
            case 'bearer':
                return StaticAuthenticator::bearer($string('token'));
            case 'basic':
                return StaticAuthenticator::basic($string('username'), $string('password'));
            case 'client_credentials':
                $scopes = array_values(array_filter(\is_array($auth['scopes'] ?? null) ? $auth['scopes'] : [], 'is_string'));
                $extra = array_filter(\is_array($auth['extra'] ?? null) ? $auth['extra'] : [], 'is_string');
                $provider = new ClientCredentialsProvider($string('token_url'), $string('client_id'), $string('client_secret'), $scopes, $string('client_auth', 'body'), array_filter($extra, 'is_string', \ARRAY_FILTER_USE_KEY), $string('token_path', 'access_token'));
                break;
            case 'provider':
                if (null === $provider) {
                    throw new \LogicException(\sprintf('The partner "%s" uses a token provider but none was given.', $partner));
                }
                break;
            default:
                return null;
        }

        $renewBefore = \is_int($auth['renew_before'] ?? null) ? $auth['renew_before'] : 60;
        $defaultTtl = \is_int($auth['default_ttl'] ?? null) ? $auth['default_ttl'] : 3600;
        $failureTtl = \is_int($auth['failure_ttl'] ?? null) ? $auth['failure_ttl'] : 10;

        return new TokenAuthenticator($this->tokens[$partner] = new TokenManager($partner, $provider, $plain, $this->cache, $this->locks, $renewBefore, $defaultTtl, $failureTtl), 'provider' === $auth['type']);
    }
}
