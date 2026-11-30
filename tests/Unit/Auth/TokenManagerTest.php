<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use Signalbox\Auth\AccessToken;
use Signalbox\Auth\TokenManager;
use Signalbox\Auth\TokenProviderInterface;
use Signalbox\Auth\TokenUnavailable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class TokenManagerTest extends TestCase
{
    private ArrayAdapter $cache;
    private FakeTokenProvider $provider;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->provider = new FakeTokenProvider();
    }

    public function testATokenIsAskedOnceThenServedFromTheCacheSharedByTheWorkers(): void
    {
        $this->provider->next[] = new AccessToken('t1', new \DateTimeImmutable('+1 hour'));

        self::assertSame('t1', $this->manager()->current()->value);
        self::assertSame('t1', $this->manager()->current()->value, 'another worker reads the same cache');
        self::assertSame(1, $this->provider->calls);
        self::assertTrue($this->manager()->state()['ok'] ?? null);
    }

    public function testATokenCloseToItsExpiryIsRenewedBeforeItIsSent(): void
    {
        $this->provider->next[] = new AccessToken('t1', new \DateTimeImmutable('+30 seconds'));
        $this->provider->next[] = new AccessToken('t2', new \DateTimeImmutable('+1 hour'));

        $this->manager()->current();

        self::assertSame('t2', $this->manager(renewBefore: 60)->current()->value);
        self::assertSame(2, $this->provider->calls);
    }

    public function testWhenRenewingFailsTheTokenThatStillWorksIsKeptAndTheFailureShows(): void
    {
        $this->provider->next[] = new AccessToken('t1', new \DateTimeImmutable('+30 seconds'));
        $this->provider->next[] = new \RuntimeException('token endpoint down');
        $this->manager()->current();

        self::assertSame('t1', $this->manager(renewBefore: 60)->current()->value);
        self::assertSame(['ok' => false, 'error' => 'token endpoint down'], array_intersect_key($this->manager()->state() ?? [], ['ok' => 0, 'error' => 0]));
    }

    public function testWithNoTokenLeftAFailingEndpointIsNotAskedAgainByEveryCall(): void
    {
        $this->provider->next[] = new \RuntimeException('token endpoint down');

        try {
            $this->manager()->current();
            self::fail('The first call reports the endpoint\'s failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('token endpoint down', $e->getMessage());
        }

        $this->expectException(TokenUnavailable::class);
        try {
            $this->manager()->current();
        } finally {
            self::assertSame(1, $this->provider->calls, 'the next calls fail at once for failure_ttl seconds');
        }
    }

    public function testARefusedTokenIsDroppedButNotAFresherOneAnotherWorkerStored(): void
    {
        $this->provider->next[] = new AccessToken('t1', new \DateTimeImmutable('+1 hour'));
        $this->provider->next[] = new AccessToken('t2', new \DateTimeImmutable('+1 hour'));
        $this->manager()->current();

        $this->manager()->drop('t0');
        self::assertSame('t1', $this->manager()->peek()?->value, 'an older refused token leaves the fresher one');

        $this->manager()->drop('t1');
        self::assertNull($this->manager()->peek());
        self::assertSame('t2', $this->manager()->current()->value);
    }

    public function testTheOperatorsRenewAsksANewTokenWhateverTheCachedOne(): void
    {
        $this->provider->next[] = new AccessToken('t1', new \DateTimeImmutable('+1 hour'));
        $this->provider->next[] = new AccessToken('t2', new \DateTimeImmutable('+1 hour'));
        $this->manager()->current();

        self::assertSame('t2', $this->manager()->renew()->value);
        self::assertSame(2, $this->provider->calls);
    }

    private function manager(int $renewBefore = 60): TokenManager
    {
        return new TokenManager('loopline', $this->provider, new MockHttpClient(), $this->cache, new LockFactory(new InMemoryStore()), $renewBefore);
    }
}

final class FakeTokenProvider implements TokenProviderInterface
{
    public int $calls = 0;

    /** @var list<AccessToken|\Throwable> */
    public array $next = [];

    public function fetch(HttpClientInterface $http): AccessToken
    {
        ++$this->calls;
        $next = array_shift($this->next) ?? throw new \LogicException('No token left to give.');
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}
