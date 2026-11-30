<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Http;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Error\Category;
use Signalbox\Error\PartnerAskedToWait;
use Signalbox\Error\PartnerQuotaReached;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerHttpClient;
use Signalbox\Http\PartnerTransport;
use Signalbox\Limit\ClientLimits;
use Signalbox\Limit\Limit;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Signalbox\Tests\Fixtures\MemorySendLog;
use Switchyard\Contracts\Failure\RetryLaterFailure;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class ClientLimitsTest extends TestCase
{
    private MemorySendLog $log;
    private ArrayAdapter $cache;
    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->log = new MemorySendLog();
        $this->cache = new ArrayAdapter();
    }

    public function testALimitIsReadLikeTollboothsAndTwoOnTheSameWindowAreRefused(): void
    {
        self::assertSame(['minute', 60, 60], [Limit::parse('60/minute')->name, Limit::parse('60/minute')->limit, Limit::parse('60/minute')->window]);
        self::assertSame(['10s', 100, 10], [Limit::parse('100/10 seconds')->name, Limit::parse('100/10 seconds')->limit, Limit::parse('100/10 seconds')->window]);

        $this->expectException(\InvalidArgumentException::class);
        Limit::parseAll(['60/minute', '100/min']);
    }

    public function testACallOverTheLimitIsHeldWithoutReachingThePartner(): void
    {
        $client = $this->client(['2/minute'], static fn (): MockResponse => new MockResponse('{}'));

        $client->request('GET', '/contacts')->getContent();
        $client->request('GET', '/contacts')->getContent();
        $held = self::caught(static fn () => $client->request('GET', '/contacts'));
        self::assertInstanceOf(PartnerQuotaReached::class, $held, 'the third call is held by a limit of 2 a minute');
        self::assertInstanceOf(RetryLaterFailure::class, $held, 'Fluxx waits for it');
        self::assertFalse($held->isBusinessFailure());
        self::assertSame('crm quota (2/minute)', $held->reason());
        self::assertGreaterThan(new \DateTimeImmutable(), $held->retryAt());

        self::assertSame(['GET /contacts', 'GET /contacts'], $this->calls, 'the partner got two calls only');
        $send = $this->log->last();
        self::assertSame([Category::Quota, PartnerTransport::HELD, null], [$send->category, $send->errorCode, $send->status], 'the held call is in the log, without a status');
    }

    public function testAHeldSendOpensNoProblemButA429FromThePartnerDoes(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($connection))->apply();
        $problems = new Problems($connection);
        $send = static fn (?int $status, string $code): Send => new Send(bin2hex(random_bytes(8)), 'crm', 'http', 'GET', 'https://crm.example/contacts', '/contacts', $status, Category::Quota, $code, 'crm quota (2/minute)', 0, 1, null, new \DateTimeImmutable());

        self::assertNull($problems->record($send(null, Send::HELD)), 'holding a call is our decision, not a failure of the partner');
        self::assertNotNull($problems->record($send(429, 'too_many')), 'a 429 the partner answered stays a problem');
    }

    public function testAPartnerThatAnswers429WithRetryAfterBlocksTheNextCalls(): void
    {
        $client = $this->client([], static fn (): MockResponse => new MockResponse('{"error": "slow down"}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '120']]));

        $asked = self::caught(static fn () => $client->request('GET', '/contacts')->getContent());
        self::assertInstanceOf(PartnerAskedToWait::class, $asked);
        self::assertSame('crm asked to wait', $asked->reason());
        self::assertEqualsWithDelta(time() + 120, $asked->retryAt()->getTimestamp(), 2);

        $held = self::caught(static fn () => $client->request('GET', '/contacts'));
        self::assertInstanceOf(PartnerQuotaReached::class, $held, 'the partner asked to wait: the next call is held');
        self::assertEqualsWithDelta(time() + 120, $held->retryAt()->getTimestamp(), 2);
        self::assertSame(['GET /contacts'], $this->calls, 'the second call did not reach the partner');
    }

    private static function caught(\Closure $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    public function testNoCallLeftInThePartnersHeadersBlocksUntilItsReset(): void
    {
        $client = $this->client([], static fn (): MockResponse => new MockResponse('{}', ['response_headers' => ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '30']]));
        $client->request('GET', '/contacts')->getContent();

        $this->expectException(PartnerQuotaReached::class);
        $client->request('GET', '/contacts');
    }

    /**
     * @param list<string>             $specs
     * @param \Closure(): MockResponse $answer
     */
    private function client(array $specs, \Closure $answer): PartnerHttpClient
    {
        $http = new MockHttpClient(function (string $method, string $url) use ($answer): MockResponse {
            $this->calls[] = $method.' '.parse_url($url, \PHP_URL_PATH);

            return $answer();
        });
        $limiters = [];
        foreach (Limit::parseAll($specs) as $limit) {
            $limiters[$limit->name] = new RateLimiterFactory(['id' => 'signalbox.crm.'.$limit->name, ...$limit->rateLimiterConfig()], new InMemoryStorage());
        }
        $limits = new ClientLimits(['crm' => $specs], ['crm' => $limiters], $this->cache);
        $factory = new PartnerClientFactory($http, $this->log, $this->cache, new LockFactory(new InMemoryStore()), limits: $limits);

        return $factory->create('crm', [
            'base_uri' => 'https://crm.example',
            'timeout' => null,
            'headers' => [],
            'request_id_header' => null,
            'auth' => ['type' => 'none'],
            'errors' => ['message' => [], 'code' => []],
            'log' => ['bodies' => 'none', 'redact' => []],
        ]);
    }
}
