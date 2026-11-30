<?php

declare(strict_types=1);

namespace Signalbox\Health;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\Problems;
use Signalbox\Log\Tables;

/**
 * Signalbox's health (design section 10): per partner, its credentials and its failure rate; then the
 * token cache.
 *
 * @internal
 */
final readonly class HealthChecks
{
    private const int MIN_CALLS = 10;

    public function __construct(
        private Connection $connection,
        private PartnerRegistry $partners,
        private ?bool $sharedTokenCache = null,
        private ?CacheItemPoolInterface $tokenCache = null,
        private float $warningRate = 0.05,
        private float $criticalRate = 0.2,
        /** @var array<string, string|null> file partners and the date their credentials expire */
        private array $filePartners = [],
        /** The pool counting the clients' limits, when a client has some. */
        private ?CacheItemPoolInterface $limitCache = null,
        private readonly Tables $tables = new Tables(),
    ) {
    }

    /**
     * @return list<HealthCheck>
     */
    public function all(): array
    {
        $now = new \DateTimeImmutable();
        $checks = [];
        foreach ($this->partners->names() as $name) {
            $checks[] = $this->credentials($name, $now);
            $checks[] = $this->failures($name, $now);
        }
        foreach ($this->filePartners as $name => $expiresAt) {
            $checks[] = $this->expiry('credentials.'.$name, $name, $expiresAt, $now) ?? new HealthCheck('credentials.'.$name, 'credentials', HealthCheck::OK, 'health.credentials.ok', [], $name);
            $checks[] = $this->failures($name, $now);
        }
        $checks[] = $this->tokenCache();
        if (null !== $this->limitCache) {
            $checks[] = $this->limitCache($this->limitCache);
        }

        return $checks;
    }

    private function credentials(string $partner, \DateTimeImmutable $now): HealthCheck
    {
        $id = 'credentials.'.$partner;
        $settings = $this->partners->settings($partner);
        $since = Problems::time($now->modify('-15 minutes'));

        $refused = $this->connection->fetchOne(
            'SELECT MAX(sent_at) FROM '.$this->tables->send." WHERE partner = ? AND category = 'auth' AND sent_at >= ?",
            [$partner, $since],
        );
        $success = $this->connection->fetchOne('SELECT MAX(sent_at) FROM '.$this->tables->send.' WHERE partner = ? AND category IS NULL', [$partner]);
        if (\is_string($refused) && (!\is_string($success) || $success < $refused)) {
            return new HealthCheck($id, 'credentials', HealthCheck::CRITICAL, 'health.credentials.refused', [], $partner);
        }

        $tokens = \in_array($settings['auth_type'], ['client_credentials', 'provider'], true) ? $this->partners->tokens($partner) : null;
        $state = $tokens?->state();
        if (null !== $tokens && null !== $state && !$state['ok']) {
            $token = $tokens->peek();
            $usable = null !== $token && (null === $token->expiresAt || $token->expiresAt > $now);

            return new HealthCheck($id, 'credentials', $usable ? HealthCheck::WARNING : HealthCheck::CRITICAL, 'health.credentials.renewal_failed', ['%error%' => mb_substr((string) $state['error'], 0, 200)], $partner);
        }

        return $this->expiry($id, $partner, $settings['expires_at'], $now)
            ?? new HealthCheck($id, 'credentials', HealthCheck::OK, 'health.credentials.ok', [], $partner);
    }

    private function expiry(string $id, string $partner, ?string $expiresAt, \DateTimeImmutable $now): ?HealthCheck
    {
        if (null === $expiresAt) {
            return null;
        }

        $expires = new \DateTimeImmutable($expiresAt);
        $days = (int) floor(($expires->getTimestamp() - $now->getTimestamp()) / 86400);

        return match (true) {
            $days < 0 => new HealthCheck($id, 'credentials', HealthCheck::CRITICAL, 'health.credentials.expired', ['%date%' => $expires->format('Y-m-d')], $partner),
            $days < 30 => new HealthCheck($id, 'credentials', $days < 7 ? HealthCheck::CRITICAL : HealthCheck::WARNING, 'health.credentials.expiring', ['%date%' => $expires->format('Y-m-d'), '%days%' => $days], $partner),
            default => null,
        };
    }

    private function failures(string $partner, \DateTimeImmutable $now): HealthCheck
    {
        $counts = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS calls, SUM(CASE WHEN category IS NULL THEN 0 ELSE 1 END) AS failed FROM '.$this->tables->send.' WHERE partner = ? AND sent_at >= ?',
            [$partner, Problems::time($now->modify('-15 minutes'))],
        ) ?: [];
        $calls = is_numeric($counts['calls'] ?? null) ? (int) $counts['calls'] : 0;
        $failed = is_numeric($counts['failed'] ?? null) ? (int) $counts['failed'] : 0;
        $id = 'failures.'.$partner;

        if ($calls < self::MIN_CALLS) {
            return new HealthCheck($id, 'failures', HealthCheck::OK, 'health.failures.few', ['%calls%' => $calls], $partner);
        }

        $rate = $failed / $calls;
        $parameters = ['%rate%' => (string) round($rate * 100, 1), '%failed%' => $failed, '%calls%' => $calls];

        return match (true) {
            $rate >= $this->criticalRate => new HealthCheck($id, 'failures', HealthCheck::CRITICAL, 'health.failures.high', $parameters, $partner),
            $rate >= $this->warningRate => new HealthCheck($id, 'failures', HealthCheck::WARNING, 'health.failures.high', $parameters, $partner),
            default => new HealthCheck($id, 'failures', HealthCheck::OK, 'health.failures.ok', $parameters, $partner),
        };
    }

    /**
     * A pool local to the machine counts each server's calls apart: the partner then gets more than its quota.
     */
    private function limitCache(CacheItemPoolInterface $pool): HealthCheck
    {
        return 1 === preg_match('/(Filesystem|PhpFiles|Apcu|Array)Adapter$/', $pool::class)
            ? new HealthCheck('limit_cache', 'limit_cache', HealthCheck::WARNING, 'health.limit_cache.local', ['%class%' => $pool::class])
            : new HealthCheck('limit_cache', 'limit_cache', HealthCheck::OK, 'health.limit_cache.shared');
    }

    private function tokenCache(): HealthCheck
    {
        $local = null !== $this->sharedTokenCache
            ? !$this->sharedTokenCache
            : null !== $this->tokenCache && 1 === preg_match('/(Filesystem|PhpFiles|Apcu|Array)Adapter$/', $this->tokenCache::class);

        return $local
            ? new HealthCheck('token_cache', 'token_cache', HealthCheck::WARNING, 'health.token_cache.local', ['%class%' => null !== $this->tokenCache ? $this->tokenCache::class : '?'])
            : new HealthCheck('token_cache', 'token_cache', HealthCheck::OK, 'health.token_cache.shared');
    }
}
