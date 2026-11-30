<?php

declare(strict_types=1);

namespace Signalbox\Limit;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The limits of the clients, counted before a call is sent, and what the partners said about theirs.
 *
 * A client's limits are Symfony rate limiters, one per window (`signalbox.<client>.<window>`, tagged
 * `rate_limiter` with `owner: signalbox`, so other products see them and only check them). A partner that
 * answers 429, 503 with Retry-After, or "0 calls left" in its rate limit headers blocks the client until it
 * said: the next calls are held without reaching it.
 */
final readonly class ClientLimits
{
    private const string LIMITER_KEY = 'signalbox';

    /**
     * @param array<string, list<string>>                               $specs    the limits of each client, as written: "60/minute"
     * @param array<string, array<string, RateLimiterFactoryInterface>> $limiters by client, then by limit name
     */
    public function __construct(
        private array $specs,
        private array $limiters,
        private CacheItemPoolInterface $blocks,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @return list<Limit>
     */
    public function limitsOf(string $client): array
    {
        return Limit::parseAll($this->specs[$client] ?? []);
    }

    public function limited(string $client): bool
    {
        return [] !== ($this->limiters[$client] ?? []);
    }

    /**
     * Counts a call of the client, or says why it must wait: a block the partner asked for, or a limit reached.
     * A held call consumes nothing.
     */
    public function acquire(string $client): ?Hold
    {
        $blocked = $this->blockedUntil($client);
        if (null !== $blocked) {
            return new Hold($blocked, \sprintf('%s asked to wait', $client), 'partner');
        }

        $limiters = $this->limiters[$client] ?? [];
        $hold = null;
        foreach ($limiters as $name => $factory) {
            $rate = $factory->create(self::LIMITER_KEY)->consume(0);
            if ($rate->getRemainingTokens() < 1) {
                $retryAt = \DateTimeImmutable::createFromInterface($rate->getRetryAfter());
                if (null === $hold || $retryAt > $hold->retryAt) {
                    $hold = new Hold($retryAt, \sprintf('%s quota (%s)', $client, $this->spec($client, $name)), $name);
                }
            }
        }
        if (null !== $hold) {
            return $hold;
        }

        foreach ($limiters as $factory) {
            $factory->create(self::LIMITER_KEY)->consume(1);
        }

        return null;
    }

    /**
     * Reads what the partner said about its own limits. Returns when to try again after a 429 or a 503 that
     * said so, and blocks the client until then, or until the reset the partner announced with no call left.
     *
     * @param array<mixed> $headers lower case names, each with its lines, as Symfony's responses give them
     */
    public function learn(string $client, int $status, array $headers): ?\DateTimeImmutable
    {
        $now = $this->now();
        $until = null;

        if (429 === $status || 503 === $status) {
            $until = $this->retryAfter(self::header($headers, 'retry-after'), $now) ?? $this->reset($headers, $now);
        } elseif ('0' === trim(self::header($headers, 'x-ratelimit-remaining') ?? self::header($headers, 'ratelimit-remaining') ?? '')) {
            $until = $this->reset($headers, $now);
        }

        if (null !== $until && $until > $now) {
            $item = $this->blocks->getItem(self::blockKey($client));
            $item->set($until->getTimestamp());
            $item->expiresAt($until);
            $this->blocks->save($item);
        }

        return 429 === $status || 503 === $status ? $until : null;
    }

    /**
     * Each limit of the client: calls left in its window, and when a call can go again (now while some are left).
     *
     * @return list<array{name: string, spec: string, limit: int, remaining: int, retryAt: \DateTimeImmutable}>
     */
    public function usage(string $client): array
    {
        $rows = [];
        foreach ($this->limiters[$client] ?? [] as $name => $factory) {
            $rate = $factory->create(self::LIMITER_KEY)->consume(0);
            $rows[] = [
                'name' => $name,
                'spec' => $this->spec($client, $name),
                'limit' => $rate->getLimit(),
                'remaining' => max(0, $rate->getRemainingTokens()),
                'retryAt' => \DateTimeImmutable::createFromInterface($rate->getRetryAfter()),
            ];
        }

        return $rows;
    }

    /**
     * Until when the partner asked the client to wait, if it still has to.
     */
    public function blockedUntil(string $client): ?\DateTimeImmutable
    {
        $item = $this->blocks->getItem(self::blockKey($client));
        $until = $item->isHit() && \is_int($item->get()) ? (new \DateTimeImmutable())->setTimestamp($item->get()) : null;

        return null !== $until && $until > $this->now() ? $until : null;
    }

    private function spec(string $client, string $name): string
    {
        foreach ($this->limitsOf($client) as $limit) {
            if ($limit->name === $name) {
                return $limit->spec;
            }
        }

        return $name;
    }

    /**
     * Retry-After: a number of seconds, or an HTTP date.
     */
    private function retryAfter(?string $value, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $value = null === $value ? '' : trim($value);
        if ('' === $value) {
            return null;
        }
        if (ctype_digit($value)) {
            return $now->modify(\sprintf('+%d seconds', (int) $value));
        }
        $date = \DateTimeImmutable::createFromFormat(\DATE_RFC7231, $value);

        return false === $date ? null : $date;
    }

    /**
     * The reset of the partner's rate limit headers: X-RateLimit-Reset (an epoch, or seconds when small) or the
     * IETF draft's RateLimit-Reset (seconds).
     *
     * @param array<mixed> $headers
     */
    private function reset(array $headers, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $value = trim(self::header($headers, 'x-ratelimit-reset') ?? self::header($headers, 'ratelimit-reset') ?? '');
        if (!ctype_digit($value)) {
            return null;
        }
        $seconds = (int) $value;

        // A value past a billion seconds is an epoch: no partner asks to wait for 30 years.
        return $seconds > 1_000_000_000 ? (new \DateTimeImmutable())->setTimestamp($seconds) : $now->modify(\sprintf('+%d seconds', $seconds));
    }

    /**
     * The first line of a header, when there is one.
     *
     * @param array<mixed> $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        $lines = $headers[$name] ?? null;
        $line = \is_array($lines) ? ($lines[0] ?? null) : $lines;

        return \is_string($line) ? $line : null;
    }

    private static function blockKey(string $client): string
    {
        return 'signalbox.block.'.$client;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
