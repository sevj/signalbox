<?php

declare(strict_types=1);

namespace Signalbox\Auth;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Keeps a partner's token: cached in a pool shared by the workers, renewed before it expires, by one
 * process at a time (the others wait for the new token instead of asking their own, which matters for
 * partners that revoke the previous token when they issue a new one).
 *
 * @internal
 */
final class TokenManager
{
    private const int LOCK_TTL = 30;

    public function __construct(
        private readonly string $partner,
        private readonly TokenProviderInterface $provider,
        private readonly HttpClientInterface $http,
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory $locks,
        private readonly int $renewBefore = 60,
        private readonly int $defaultTtl = 3600,
        private readonly int $failureTtl = 10,
    ) {
    }

    /**
     * The token to send now: the cached one, or a new one when it is missing or about to expire. When
     * renewing fails but the cached token still works, the cached token is returned and the failure
     * is kept in the state.
     */
    public function current(): AccessToken
    {
        $cached = $this->cached();
        if (null !== $cached && !$this->due($cached)) {
            return $cached;
        }
        $this->failFast($cached);

        $lock = $this->locks->createLock('signalbox.token.'.$this->partner, self::LOCK_TTL);
        $lock->acquire(true);

        try {
            // Another process may have renewed it, or failed to, while this one waited for the lock.
            $cached = $this->cached();
            if (null !== $cached && !$this->due($cached)) {
                return $cached;
            }
            $this->failFast($cached);

            try {
                $token = $this->provider->fetch($this->http);
            } catch (\Throwable $e) {
                $this->saveState(false, $e->getMessage());
                if (null !== $cached && $this->usable($cached)) {
                    return $cached;
                }

                $this->rememberFailure($e->getMessage());

                throw $e;
            }

            $this->cache->deleteItem($this->key().'.failed');

            $this->save($token);
            $this->saveState(true, null);

            return $token;
        } finally {
            $lock->release();
        }
    }

    /**
     * The cached token, without renewing it: for the screens.
     */
    public function peek(): ?AccessToken
    {
        return $this->cached();
    }

    /**
     * Asks a new token now, whatever the cached one: the operator's "Renew the token".
     */
    public function renew(): AccessToken
    {
        $this->cache->deleteItem($this->key());
        $this->cache->deleteItem($this->key().'.failed');

        return $this->current();
    }

    /**
     * Forgets the token the partner refused. Given the refused value, a fresher token stored by another
     * worker meanwhile is kept.
     */
    public function drop(?string $refused): void
    {
        $cached = $this->cached();
        if (null === $cached || (null !== $refused && $cached->value !== $refused)) {
            return;
        }

        $this->cache->deleteItem($this->key());
    }

    /**
     * The last renewal attempt: whether it worked, when, and the error.
     *
     * @return array{ok: bool, at: string, error: ?string}|null
     */
    public function state(): ?array
    {
        $item = $this->cache->getItem($this->key().'.state');
        $state = $item->isHit() ? $item->get() : null;

        return \is_array($state) && \is_bool($state['ok'] ?? null) && \is_string($state['at'] ?? null)
            ? ['ok' => $state['ok'], 'at' => $state['at'], 'error' => \is_string($state['error'] ?? null) ? $state['error'] : null]
            : null;
    }

    /**
     * While the token endpoint is known to be failing and no token works, calls fail at once instead of
     * each asking for a token in turn.
     */
    private function failFast(?AccessToken $cached): void
    {
        if (0 === $this->failureTtl || (null !== $cached && $this->usable($cached))) {
            return;
        }

        $item = $this->cache->getItem($this->key().'.failed');
        if ($item->isHit() && \is_array($failure = $item->get()) && \is_string($failure['error'] ?? null) && \is_int($failure['at'] ?? null)) {
            throw new TokenUnavailable(\sprintf('The last token request failed %d s ago, not asking again for %d s: %s', time() - $failure['at'], max(0, $failure['at'] + $this->failureTtl - time()), $failure['error']));
        }
    }

    private function rememberFailure(string $error): void
    {
        if (0 === $this->failureTtl) {
            return;
        }

        $item = $this->cache->getItem($this->key().'.failed');
        $item->set(['error' => $error, 'at' => time()]);
        $item->expiresAfter($this->failureTtl);
        $this->cache->save($item);
    }

    private function cached(): ?AccessToken
    {
        $item = $this->cache->getItem($this->key());
        if (!$item->isHit()) {
            return null;
        }

        $data = $item->get();
        if (!\is_array($data) || !\is_string($data['value'] ?? null) || !\is_string($data['header'] ?? null) || !\is_string($data['format'] ?? null)) {
            return null;
        }

        $expires = \is_int($data['expires'] ?? null) ? (new \DateTimeImmutable())->setTimestamp($data['expires']) : null;

        return new AccessToken($data['value'], $expires, $data['header'], $data['format']);
    }

    private function save(AccessToken $token): void
    {
        $expiresAt = $token->expiresAt ?? new \DateTimeImmutable('+'.$this->defaultTtl.' seconds');
        $item = $this->cache->getItem($this->key());
        $item->set([
            'value' => $token->value,
            'expires' => $expiresAt->getTimestamp(),
            'header' => $token->header,
            'format' => $token->format,
        ]);
        $item->expiresAt($expiresAt);
        $this->cache->save($item);
    }

    private function saveState(bool $ok, ?string $error): void
    {
        $item = $this->cache->getItem($this->key().'.state');
        $item->set(['ok' => $ok, 'at' => (new \DateTimeImmutable())->format(\DATE_ATOM), 'error' => $error]);
        $this->cache->save($item);
    }

    /** Within renew_before seconds of its expiry. */
    private function due(AccessToken $token): bool
    {
        return null !== $token->expiresAt && $token->expiresAt->getTimestamp() - $this->renewBefore <= time();
    }

    private function usable(AccessToken $token): bool
    {
        return null === $token->expiresAt || $token->expiresAt->getTimestamp() > time() + 5;
    }

    private function key(): string
    {
        return 'signalbox.token.'.$this->partner;
    }
}
