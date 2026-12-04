<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Signalbox\Context\CurrentCause;
use Signalbox\Context\SendContext;
use Signalbox\Error\Category;
use Signalbox\Error\PartnerCallFailed;
use Signalbox\Error\PartnerClientFailed;
use Signalbox\Error\PartnerServerFailed;
use Signalbox\Error\PartnerTransportFailed;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerHttpClient;
use Signalbox\Log\Redactor;
use Signalbox\Log\Send;
use Signalbox\Tests\Fixtures\MemorySendLog;
use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Failure\CategorizedFailure;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class PartnerClientTest extends TestCase
{
    private MemorySendLog $log;
    private ArrayAdapter $cache;

    /** @var list<string> */
    private array $calls = [];

    public ?ObjectReference $cause = null;
    private SendContext $context;

    protected function setUp(): void
    {
        $this->context = new SendContext();
        $this->cause = null;
        $this->log = new MemorySendLog();
        $this->cache = new ArrayAdapter();
        $this->calls = [];
    }

    public function testItSendsTheTokenAndKeepsItBetweenCalls(): void
    {
        $tokens = 0;
        $client = $this->client(function (string $method, string $url, array $options) use (&$tokens): ResponseInterface {
            if (str_ends_with($url, '/oauth/token')) {
                ++$tokens;

                return new JsonMockResponse(['access_token' => 'tok-'.$tokens, 'expires_in' => 3600]);
            }

            return new JsonMockResponse(['auth' => $this->header($options, 'authorization')]);
        });

        $first = $client->request('GET', '/contacts')->toArray();
        $second = $client->request('GET', '/contacts')->toArray();

        self::assertSame(['auth' => 'Bearer tok-1'], $first);
        self::assertSame(['auth' => 'Bearer tok-1'], $second);
        self::assertSame(1, $tokens);
        self::assertSame(['POST /oauth/token', 'GET /contacts', 'GET /contacts'], $this->calls);
    }

    public function testItRenewsTheTokenOnceAndReplaysTheRequestAfterA401(): void
    {
        $tokens = 0;
        $client = $this->client(function (string $method, string $url, array $options) use (&$tokens): ResponseInterface {
            if (str_ends_with($url, '/oauth/token')) {
                ++$tokens;

                return new JsonMockResponse(['access_token' => 'tok-'.$tokens, 'expires_in' => 3600]);
            }

            return 'Bearer tok-1' === $this->header($options, 'authorization')
                ? new JsonMockResponse(['error' => 'invalid_token', 'error_description' => 'Token revoked'], ['http_code' => 401])
                : new JsonMockResponse(['ok' => true]);
        });

        $response = $client->request('POST', '/contacts', ['json' => ['email' => 'a@b.example']]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true], $response->toArray());
        self::assertSame(2, $tokens);
        self::assertSame(['POST /oauth/token', 'POST /contacts', 'POST /oauth/token', 'POST /contacts'], $this->calls);

        $send = $this->log->last();
        self::assertSame(200, $send->status);
        self::assertSame(2, $send->attempts);
        self::assertNull($send->category);
    }

    public function testASecond401IsAnAuthFailureWithThePartnersMessage(): void
    {
        $client = $this->client(static fn (string $method, string $url): ResponseInterface => str_ends_with($url, '/oauth/token')
            ? new JsonMockResponse(['access_token' => uniqid(), 'expires_in' => 3600])
            : new JsonMockResponse(['error' => 'invalid_token', 'error_description' => 'Client is disabled'], ['http_code' => 401]));

        try {
            $client->request('GET', '/contacts')->toArray();
            self::fail('A refused call must throw.');
        } catch (PartnerClientFailed $e) {
            self::assertInstanceOf(ClientExceptionInterface::class, $e);
            self::assertSame(Category::Auth, $e->category);
            self::assertSame(2, $e->attempts);
            self::assertSame('crm refused the credentials for GET /contacts (401 invalid_token): Client is disabled', $e->getMessage());
        }

        self::assertSame(['POST /oauth/token', 'GET /contacts', 'POST /oauth/token', 'GET /contacts'], $this->calls);
    }

    public function testARejectedCallIsABusinessFailureToldInThePartnersWords(): void
    {
        $client = $this->client(static fn (string $method, string $url): ResponseInterface => str_ends_with($url, '/oauth/token')
            ? new JsonMockResponse(['access_token' => 't', 'expires_in' => 3600])
            : new JsonMockResponse([['message' => 'Email: invalid email address', 'errorCode' => 'INVALID_EMAIL_ADDRESS', 'fields' => ['Email']]], ['http_code' => 400]));

        try {
            $client->request('POST', '/services/data/v61.0/sobjects/Contact', ['json' => ['Email' => 'x']])->getContent();
            self::fail('A rejected call must throw.');
        } catch (PartnerCallFailed $e) {
            self::assertInstanceOf(CategorizedFailure::class, $e);
            self::assertTrue($e->isBusinessFailure());
            self::assertSame('crm rejected POST /services/data/v61.0/sobjects/Contact (400 INVALID_EMAIL_ADDRESS): Email: invalid email address', $e->getMessage());
            self::assertSame($this->log->last()->id, $e->sendId);
        }

        $send = $this->log->last();
        self::assertSame(Category::Rejected, $send->category);
        self::assertSame('INVALID_EMAIL_ADDRESS', $send->errorCode);
        self::assertSame('/services/data/v61.0/sobjects/Contact', $send->endpoint);
    }

    public function testAnHtmlErrorPageGivesItsTitle(): void
    {
        $client = $this->client(static fn (string $method, string $url): ResponseInterface => str_ends_with($url, '/oauth/token')
            ? new JsonMockResponse(['access_token' => 't', 'expires_in' => 3600])
            : new MockResponse('<html><head><title>503 Service Temporarily Unavailable</title></head><body>…</body></html>', ['http_code' => 503, 'response_headers' => ['content-type' => 'text/html']]));

        $this->expectException(PartnerServerFailed::class);
        $this->expectExceptionMessage('crm failed on GET /stock/AB-1042 (503): 503 Service Temporarily Unavailable');

        try {
            $client->request('GET', '/stock/AB-1042')->getHeaders();
        } finally {
            self::assertSame('/stock/{id}', $this->log->last()->endpoint);
            self::assertSame(Category::PartnerFailure, $this->log->last()->category);
        }
    }

    public function testAResponseNobodyReadsIsLoggedAnyway(): void
    {
        $client = $this->client(static fn (string $method, string $url): ResponseInterface => str_ends_with($url, '/oauth/token')
            ? new JsonMockResponse(['access_token' => 't', 'expires_in' => 3600])
            : new JsonMockResponse(['message' => 'Quota exceeded'], ['http_code' => 429]));

        try {
            $response = $client->request('GET', '/tracking/1');
            unset($response);
        } catch (ClientExceptionInterface) {
        }

        self::assertSame(Category::Quota, $this->log->last()->category);
        self::assertSame('Quota exceeded', $this->log->last()->errorMessage);
    }

    public function testANetworkFailureIsATransportFailure(): void
    {
        $client = $this->client(static fn (string $method, string $url): ResponseInterface => str_ends_with($url, '/oauth/token')
            ? new JsonMockResponse(['access_token' => 't', 'expires_in' => 3600])
            : new MockResponse('', ['error' => 'Connection refused']));

        try {
            $client->request('POST', '/orders', ['body' => 'x'])->getStatusCode();
            self::fail('An unreachable partner must throw.');
        } catch (PartnerTransportFailed $e) {
            self::assertSame(Category::Network, $e->category);
        }

        self::assertSame(Category::Network, $this->log->last()->category);
    }

    public function testCredentialsThatCannotBeObtainedFailBeforeSending(): void
    {
        $client = $this->client(static fn (): ResponseInterface => new JsonMockResponse(['error' => 'invalid_client'], ['http_code' => 401]));

        try {
            $client->request('GET', '/contacts');
            self::fail('A call without credentials must throw.');
        } catch (PartnerTransportFailed $e) {
            self::assertSame(Category::Auth, $e->category);
            self::assertStringContainsString('invalid_client', $e->getMessage());
        }

        self::assertSame(['POST /oauth/token'], $this->calls);
        self::assertCount(2, $this->log->sends);
        self::assertSame('/contacts', $this->log->sends[1]->endpoint, 'grouped with the calls that left');
        self::assertSame('https://crm.example/contacts', $this->log->sends[1]->url);
    }

    public function testEndpointsGroupIdsButKeepVersionsAndWords(): void
    {
        $redactor = new Redactor();

        self::assertSame('/api/partner/stock/{id}', $redactor->endpoint('https://p.example/api/partner/stock/p_012'));
        self::assertSame('/oauth2/token', $redactor->endpoint('https://p.example/oauth2/token'));
        self::assertSame('/v2/orders/{id}', $redactor->endpoint('https://p.example/v2/orders/AB-1042'));
        self::assertSame('/s3/{id}', $redactor->endpoint('https://p.example/s3/42'));
        self::assertSame('/api/wholesale/stock/{id}', $redactor->endpoint('https://p.example/api/wholesale/stock/ER-NGHT-1K'), 'a SKU in parts with a single digit is an identifier too');
        self::assertSame('/client-credentials', $redactor->endpoint('https://p.example/client-credentials'), 'words in parts stay');
    }

    public function testADeclaredPathNamesTheEndpoint(): void
    {
        $redactor = new Redactor(Redactor::DEFAULT_PATTERNS, ['PUT /stock/{sku}', '/contacts/{id}/notes']);

        self::assertSame('/api/wholesale/stock/{sku}', $redactor->endpoint('https://p.example/api/wholesale/stock/ER-HOUS-1K'), 'under the base path, with the declared name');
        self::assertSame('/contacts/{id}/notes', $redactor->endpoint('https://p.example/contacts/hello/notes'), 'even a word in the identifier\'s place');
        self::assertSame('/orders/{id}', $redactor->endpoint('https://p.example/orders/4242'), 'an undeclared path falls back on the guess');
    }

    public function testWhileTheTokenEndpointFailsCallsFailAtOnce(): void
    {
        $client = $this->client(static fn (): ResponseInterface => new MockResponse('<title>503 Service Unavailable</title>', ['http_code' => 503]));

        foreach ([1, 2, 3] as $call) {
            try {
                $client->request('GET', '/contacts');
                self::fail('A call without credentials must throw.');
            } catch (PartnerTransportFailed $e) {
                self::assertSame(Category::Auth, $e->category);
                if ($call > 1) {
                    self::assertStringContainsString('not asking again', $e->getMessage());
                }
            }
        }

        self::assertSame(['POST /oauth/token'], $this->calls);
    }

    public function testWithoutAFailureTtlEveryCallAsksForAToken(): void
    {
        $tokenRequests = 0;
        $client = $this->client(static function (string $method, string $url) use (&$tokenRequests): ResponseInterface {
            if (str_ends_with($url, '/oauth/token') && 1 === ++$tokenRequests) {
                return new MockResponse('', ['http_code' => 503]);
            }

            return new JsonMockResponse(['access_token' => 't', 'expires_in' => 3600]);
        }, ['type' => 'client_credentials', 'token_url' => 'https://crm.example/oauth/token', 'client_id' => 'id', 'client_secret' => 'secret', 'failure_ttl' => 0]);

        try {
            $client->request('GET', '/contacts');
        } catch (PartnerTransportFailed) {
        }
        $client->request('GET', '/contacts')->getContent();

        self::assertSame(['POST /oauth/token', 'POST /oauth/token', 'GET /contacts'], $this->calls);
    }

    public function testASendKeepsItsCauseAndTags(): void
    {
        $client = $this->client(static fn (): ResponseInterface => new JsonMockResponse([]), ['type' => 'none']);
        $this->cause = new ObjectReference('fluxx', 'step_run', '01JDZ4K7');

        $this->context->tagged(['order' => 10482, 'shop' => 'lyon'], static function () use ($client): void {
            $client->request('POST', '/orders', ['json' => [], 'signalbox_tags' => ['shop' => 'paris', 'retry' => false]])->getContent();
        });
        $client->request('GET', '/orders/1')->getContent();

        self::assertSame('fluxx:step_run:01JDZ4K7', $this->log->sends[0]->cause);
        self::assertSame('fluxx:step_run:01JDZ4K7', $this->log->sends[0]->work);
        self::assertSame(['order' => '10482', 'shop' => 'paris', 'retry' => 'false'], $this->log->sends[0]->tags);
        self::assertSame([], $this->log->sends[1]->tags);
    }

    public function testStaticCredentialsAreNeverReplayed(): void
    {
        $client = $this->client(static fn (): ResponseInterface => new JsonMockResponse(['message' => 'Bad key'], ['http_code' => 401]), ['type' => 'api_key', 'name' => 'X-Api-Key', 'value' => 'secret', 'in' => 'header']);

        $response = $client->request('GET', '/tracking/1');

        self::assertSame(401, $response->getStatusCode());
        $response->getContent(false);
        self::assertSame(['GET /tracking/1'], $this->calls);
        self::assertSame(1, $this->log->last()->attempts);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('callerCredentials')]
    public function testACallKeepsItsOwnAuthorization(array $options, string $expected): void
    {
        $client = $this->client(fn (string $method, string $url, array $sent): ResponseInterface => new JsonMockResponse(['auth' => $this->header($sent, 'authorization')]));

        self::assertSame(['auth' => $expected], $client->request('GET', '/me', $options)->toArray());
        self::assertSame(['GET /me'], $this->calls, 'No token is asked for it.');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function callerCredentials(): iterable
    {
        yield 'header' => [['headers' => ['Authorization' => 'Bearer user']], 'Bearer user'];
        yield 'header in lower case' => [['headers' => ['authorization' => 'Bearer user']], 'Bearer user'];
        yield 'header line' => [['headers' => ['Authorization: Bearer user']], 'Bearer user'];
        yield 'auth_bearer' => [['auth_bearer' => 'user'], 'Bearer user'];
        yield 'auth_basic' => [['auth_basic' => ['id', 'secret']], 'Basic '.base64_encode('id:secret')];
    }

    public function testA401OnACallsOwnAuthorizationKeepsThePartnersToken(): void
    {
        $client = $this->client(fn (string $method, string $url, array $sent): ResponseInterface => match (true) {
            str_ends_with($url, '/oauth/token') => new JsonMockResponse(['access_token' => 'tok', 'expires_in' => 3600]),
            'Bearer user' === $this->header($sent, 'authorization') => new JsonMockResponse([], ['http_code' => 401]),
            default => new JsonMockResponse([]),
        });

        $client->request('GET', '/contacts')->toArray();
        self::assertSame(401, $client->request('GET', '/me', ['auth_bearer' => 'user'])->getStatusCode());
        $client->request('GET', '/contacts')->toArray();

        self::assertSame(['POST /oauth/token', 'GET /contacts', 'GET /me', 'GET /contacts'], $this->calls);
    }

    public function testAnApiKeyIsSentNextToTheCallsOwnAuthorization(): void
    {
        $client = $this->client(fn (string $method, string $url, array $sent): ResponseInterface => new JsonMockResponse([$this->header($sent, 'authorization'), $this->header($sent, 'x-api-key')]), ['type' => 'api_key', 'name' => 'X-Api-Key', 'value' => 'secret']);

        self::assertSame(['Bearer user', 'secret'], $client->request('GET', '/me', ['auth_bearer' => 'user'])->toArray());
    }

    public function testAnExpectedStatusIsLoggedAsAnsweredAndStillThrown(): void
    {
        $client = $this->client(static fn (): ResponseInterface => new JsonMockResponse(['message' => 'Unknown contact'], ['http_code' => 404]), ['type' => 'none'], [404]);

        try {
            $client->request('GET', '/contacts/1')->toArray();
            self::fail('Reading the response must throw.');
        } catch (PartnerClientFailed $e) {
            self::assertSame(Category::Rejected, $e->category);
            self::assertSame('Unknown contact', $e->partnerMessage);
        }

        $send = $this->log->last();
        self::assertSame(404, $send->status);
        self::assertFalse($send->failed());
        self::assertNull($send->errorMessage);
    }

    public function testAnotherStatusStaysAFailure(): void
    {
        $client = $this->client(static fn (): ResponseInterface => new JsonMockResponse([], ['http_code' => 400]), ['type' => 'none'], [404]);

        $client->request('GET', '/contacts/1')->getContent(false);

        self::assertSame(Category::Rejected, $this->log->last()->category);
    }

    public function testTheTokenEndpointHasNoExpectedStatus(): void
    {
        $client = $this->client(static fn (): ResponseInterface => new JsonMockResponse([], ['http_code' => 404]), null, [404]);

        try {
            $client->request('GET', '/contacts/1');
            self::fail('No token, no call.');
        } catch (PartnerTransportFailed) {
        }

        self::assertSame([], array_filter($this->log->sends, static fn (Send $send): bool => !$send->failed()));
    }

    public function testSecretsInTheQueryAreNotLogged(): void
    {
        $client = $this->client(static fn (): ResponseInterface => new JsonMockResponse([]), ['type' => 'api_key', 'name' => 'api_key', 'value' => 'secret', 'in' => 'query']);

        $client->request('GET', '/tracking/1', ['query' => ['lang' => 'fr']])->getContent();

        self::assertStringNotContainsString('secret', $this->log->last()->url);
        self::assertStringContainsString('lang=fr', $this->log->last()->url);
    }

    /**
     * @param \Closure(string, string, array<string, mixed>): ResponseInterface $handler
     * @param array<string, mixed>|null                                         $auth
     * @param list<int>                                                         $expected
     */
    private function client(\Closure $handler, ?array $auth = null, array $expected = []): PartnerHttpClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($handler): ResponseInterface {
            $this->calls[] = $method.' '.parse_url($url, \PHP_URL_PATH);

            return $handler($method, $url, array_filter($options, 'is_string', \ARRAY_FILTER_USE_KEY));
        });

        $cause = new CurrentCause([new class($this) implements CurrentCauseProviderInterface {
            public function __construct(private readonly PartnerClientTest $test)
            {
            }

            public function currentCause(): ?ObjectReference
            {
                return $this->test->cause;
            }
        }]);
        $factory = new PartnerClientFactory($http, $this->log, $this->cache, new LockFactory(new InMemoryStore()), $this->context, $cause);

        return $factory->create('crm', [
            'base_uri' => 'https://crm.example',
            'timeout' => null,
            'headers' => [],
            'request_id_header' => 'X-Request-Id',
            'expected_statuses' => $expected,
            'auth' => $auth ?? ['type' => 'client_credentials', 'token_url' => 'https://crm.example/oauth/token', 'client_id' => 'id', 'client_secret' => 'secret'],
            'errors' => ['message' => [], 'code' => []],
            'log' => ['bodies' => 'none', 'redact' => []],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function header(array $options, string $name): ?string
    {
        $headers = $options['normalized_headers'] ?? null;
        $lines = \is_array($headers) ? ($headers[$name] ?? null) : null;
        $line = \is_array($lines) ? ($lines[0] ?? null) : null;

        return \is_string($line) ? substr($line, \strlen($name) + 2) : null;
    }
}
