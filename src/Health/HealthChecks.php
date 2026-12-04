<?php

declare(strict_types=1);

namespace Signalbox\Health;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Cache\CacheItemPoolInterface;
use Signalbox\Error\Category;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\LastSends;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\Tables;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Signalbox's health (design section 10): per partner, its credentials and its failure rate; then the
 * token cache.
 *
 * @internal
 */
final class HealthChecks implements ResetInterface
{
    /** @var list<HealthCheck>|null */
    private ?array $checks = null;

    private const int MIN_CALLS = 10;

    public function __construct(
        private readonly Connection $connection,
        private readonly PartnerRegistry $partners,
        private readonly ?bool $sharedTokenCache = null,
        private readonly ?CacheItemPoolInterface $tokenCache = null,
        private readonly float $warningRate = 0.05,
        private readonly float $criticalRate = 0.2,
        /** @var array<string, string|null> file partners and the date their credentials expire */
        private readonly array $filePartners = [],
        /** The pool counting the clients' limits, when a client has some. */
        private readonly ?CacheItemPoolInterface $limitCache = null,
        private readonly Tables $tables = new Tables(),
    ) {
    }

    /**
     * Read once per request: the health report, the alert signals and the home page ask for them.
     *
     * @return list<HealthCheck>
     */
    public function all(): array
    {
        return $this->checks ??= $this->read();
    }

    public function reset(): void
    {
        $this->checks = null;
    }

    /**
     * @return list<HealthCheck>
     */
    private function read(): array
    {
        $now = new \DateTimeImmutable();
        $checks = [];
        $names = $this->partners->names();
        $recent = $this->recent(array_values(array_unique([...$names, ...array_map(strval(...), array_keys($this->filePartners))])), $now);
        $refused = array_filter(array_map(static fn (array $calls): ?string => $calls['refused'], $recent), static fn (?string $at): bool => null !== $at);
        // Only a partner that refused its credentials has a last success to compare with.
        $successes = (new LastSends($this->connection, $this->tables))->successes(array_values(array_filter($names, static fn (string $name): bool => isset($refused[$name]))));
        foreach ($names as $name) {
            $checks[] = $this->credentials($name, $refused[$name] ?? null, $successes[$name] ?? null, $now);
            $checks[] = $this->failures($name, $recent[$name] ?? null);
        }
        foreach ($this->filePartners as $name => $expiresAt) {
            $checks[] = $this->expiry('credentials.'.$name, $name, $expiresAt, $now) ?? new HealthCheck('credentials.'.$name, 'credentials', HealthCheck::OK, 'health.credentials.ok', [], $name);
            $checks[] = $this->failures($name, $recent[$name] ?? null);
        }
        $checks[] = $this->tokenCache();
        if (null !== $this->limitCache) {
            $checks[] = $this->limitCache($this->limitCache);
        }

        return $checks;
    }

    /**
     * Each partner's last 15 minutes: the calls that reached it, those that failed on its side, and when it last
     * refused the credentials.
     *
     * @param list<string> $partners
     *
     * @return array<string, array{calls: int, failed: int, refused: ?string}> the partners called since
     */
    private function recent(array $partners, \DateTimeImmutable $now): array
    {
        if ([] === $partners) {
            return [];
        }

        // The partner's health: a call held by a quota never reached it, and a refused content (rejected) or a
        // request to wait (quota) is the partner answering as it should. Only what went wrong on its side counts.
        $failing = [Category::Network, Category::Auth, Category::PartnerFailure, Category::UnexpectedResponse];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT partner, SUM(CASE WHEN error_code = ? THEN 0 ELSE 1 END) AS calls, SUM(CASE WHEN category IN (?) THEN 1 ELSE 0 END) AS failed, MAX(CASE WHEN category = ? THEN sent_at ELSE NULL END) AS refused FROM '.$this->tables->send.' WHERE partner IN (?) AND sent_at >= ? GROUP BY partner',
            [Send::HELD, array_map(static fn (Category $category): string => $category->value, $failing), Category::Auth->value, $partners, Problems::time($now->modify('-15 minutes'))],
            [ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING],
        );

        $recent = [];
        foreach ($rows as $row) {
            if (\is_string($row['partner'])) {
                $recent[$row['partner']] = [
                    'calls' => is_numeric($row['calls']) ? (int) $row['calls'] : 0,
                    'failed' => is_numeric($row['failed']) ? (int) $row['failed'] : 0,
                    'refused' => \is_string($row['refused']) ? $row['refused'] : null,
                ];
            }
        }

        return $recent;
    }

    private function credentials(string $partner, ?string $refused, ?string $success, \DateTimeImmutable $now): HealthCheck
    {
        $id = 'credentials.'.$partner;
        $settings = $this->partners->settings($partner);

        if (null !== $refused && (null === $success || $success < $refused)) {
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

    /**
     * @param array{calls: int, failed: int, refused: ?string}|null $recent
     */
    private function failures(string $partner, ?array $recent): HealthCheck
    {
        $calls = $recent['calls'] ?? 0;
        $failed = $recent['failed'] ?? 0;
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
