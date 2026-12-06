<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Board;
use Signalbox\Dashboard\Home\HomeStatus;
use Signalbox\Dashboard\Home\HomeStatusView;
use Signalbox\Error\Category;
use Signalbox\Health\HealthChecks;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Translation\IdentityTranslator;

final class HomeStatusTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testAnOpenProblemIsNamedWithWhatFailedAndLeadsToTheProblems(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->send('GET', '/contacts/{id}');
        }
        for ($i = 0; $i < 3; ++$i) {
            $this->send('POST', '/contacts', Category::Rejected, 'Email: invalid email address');
        }
        $this->log->flush();

        $status = $this->home()->current($this->now());

        self::assertSame(HomeStatusView::FAILING, $status->state());
        $problem = $status->problems()[0];
        self::assertSame('crm_api', $problem->label());
        self::assertSame('POST /contacts · Email: invalid email address', $problem->detail());
        self::assertStringStartsWith('/signalbox_problem?id=', $problem->url());
        self::assertSame('/signalbox_problems?state=open', $status->screen(), 'the oldest problem leads the list');
        self::assertSame(10, $status->pulse()->total());
        self::assertSame(3, $status->pulse()->failures());
        self::assertSame(0, $status->recoveredToday());
    }

    public function testTheDayCountsTheSendsByHourAndTheHeldOnesAreNoFailure(): void
    {
        $this->send('GET', '/contacts/{id}', at: 'today 09:10');
        $this->send('GET', '/contacts/{id}', at: 'today 11:20');
        $this->send('GET', '/contacts/{id}', Category::PartnerFailure, 'Bad gateway', at: 'today 11:30');
        $this->send('GET', '/contacts/{id}', Category::Quota, null, Send::HELD, at: 'today 11:40');
        $this->send('GET', '/contacts/{id}', at: 'yesterday 23:00');
        $this->log->flush();

        $status = $this->home()->current($this->now());

        self::assertSame(4, $status->pulse()->total(), 'yesterday is not today');
        self::assertSame(1, $status->pulse()->failures());
        self::assertSame(['hour' => 11, 'count' => 3], $status->pulse()->peak());
    }

    public function testRightNowShowsTheSendsWaitingForAnAnswerFirstThenTheLatest(): void
    {
        $this->send('GET', '/contacts/{id}', at: 'today 11:00');
        $this->send('POST', '/shipments', at: 'today 10:00');
        for ($i = 0; $i < 5; ++$i) {
            $this->send('GET', '/contacts/{id}', at: 'today 11:5'.$i);
        }
        $this->log->flush();
        // The partner acknowledged the shipment and will tell later whether it went through.
        $this->connection->executeStatement("UPDATE signalbox_send SET outcome = 'progress' WHERE endpoint = '/shipments'");

        $status = $this->home()->current($this->now());

        self::assertSame(HomeStatusView::CALM, $status->state());
        self::assertSame(1, $status->awaiting());
        $rows = $status->rows();
        self::assertCount(5, $rows);
        self::assertSame(['running', 'POST /shipments · 200 · outcome.summary.progress'], [$rows[0]->tone(), $rows[0]->what()]);
        self::assertSame(['ok', 'GET /contacts/{id} · 200'], [$rows[1]->tone(), $rows[1]->what()]);
        self::assertStringStartsWith('/signalbox_send?id=', $rows[1]->url());
    }

    public function testWithoutPartnerItIsEmpty(): void
    {
        self::assertSame(HomeStatusView::EMPTY, $this->home(false)->current($this->now())->state());
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today 12:00');
    }

    private function home(bool $partners = true): HomeStatus
    {
        $settings = ['base_uri' => 'https://crm.example', 'timeout' => null, 'auth_type' => 'api_key', 'expires_at' => null, 'bodies' => 'none', 'request_id_header' => null, 'health_path' => null, 'message_paths' => [], 'code_paths' => [], 'renew_before' => 60];
        $factory = (new \ReflectionClass(PartnerClientFactory::class))->newInstanceWithoutConstructor();
        $registry = new PartnerRegistry($partners ? ['crm_api' => $settings] : [], new ServiceLocator([]), $factory);
        $urls = new class implements UrlGeneratorInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return '/'.$name.([] !== $parameters ? '?'.http_build_query($parameters) : '');
            }

            public function setContext(RequestContext $context): void
            {
            }

            public function getContext(): RequestContext
            {
                return new RequestContext();
            }
        };

        return new HomeStatus(new Board($this->connection, $registry), $registry, new HealthChecks($this->connection, $registry), new IdentityTranslator(), $urls);
    }

    private function send(string $method, string $endpoint, ?Category $category = null, ?string $message = null, ?string $code = null, string $at = 'today 11:55'): void
    {
        $this->log->record(new Send(
            id: bin2hex(random_bytes(8)),
            partner: 'crm_api',
            channel: 'http',
            method: $method,
            url: 'https://crm.example'.$endpoint,
            endpoint: $endpoint,
            status: match ($category) {
                null => 200,
                Category::PartnerFailure => 502,
                default => 400,
            },
            category: $category,
            errorCode: $code,
            errorMessage: $message,
            durationMs: 120,
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable($at),
        ));
    }
}
