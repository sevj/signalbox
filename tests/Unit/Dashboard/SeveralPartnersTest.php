<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Board;
use Signalbox\Dashboard\SendGroups;
use Signalbox\Dashboard\Suite\SignalboxPartnerSection;
use Signalbox\Error\Category;
use Signalbox\Health\HealthCheck;
use Signalbox\Health\HealthChecks;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Signalbox\Tests\Fixtures\CountingMiddleware;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * Several partners read together: each keeps its own figures, and more partners take no more queries.
 */
final class SeveralPartnersTest extends TestCase
{
    private Connection $connection;
    private CountingMiddleware $counter;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->counter = new CountingMiddleware();
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], (new Configuration())->setMiddlewares([$this->counter]));
        (new SignalboxSchema($this->connection))->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testEachPartnerKeepsItsOwnFigures(): void
    {
        $this->send('a', '-10 minutes', duration: 100);
        $this->send('a', '-5 minutes', Category::PartnerFailure, 503, 900);
        $this->send('b', '-3 hours');
        $this->send('b', '-2 hours', Category::Rejected, 422);
        $this->log->flush();

        $rows = $this->board(3)->rows(['a', 'b', 'c'], new \DateTimeImmutable());

        self::assertSame([2, 1, 900, 1], [$rows['a']['calls'], $rows['a']['failures'], $rows['a']['p95'], $rows['a']['problems']]);
        self::assertSame([0, 0, null, 1], [$rows['b']['calls'], $rows['b']['failures'], $rows['b']['p95'], $rows['b']['problems']], 'nothing in the last hour');
        self::assertIsArray($rows['a']['last_failure']);
        self::assertSame('partner_failure', $rows['a']['last_failure']['category']);
        self::assertIsArray($rows['b']['last_failure']);
        self::assertSame('rejected', $rows['b']['last_failure']['category'], 'the last failure is kept past the hour');
        self::assertNull($rows['c']['last_failure']);
        self::assertIsArray($rows['c']['auth']);
        self::assertSame('unknown', $rows['c']['auth']['state']);
    }

    public function testTheHourIsCountedByFiveMinuteSlotsWithThe95thPercentile(): void
    {
        $now = new \DateTimeImmutable('2026-12-06 10:00:00');
        $this->send('a', '2026-12-06 09:01:00', duration: 10);
        $this->send('a', '2026-12-06 09:29:59', duration: 20);
        $this->send('a', '2026-12-06 09:30:00', Category::PartnerFailure, 503, 30);
        foreach (range(1, 17) as $i) {
            $this->send('a', '2026-12-06 09:59:'.str_pad((string) $i, 2, '0', \STR_PAD_LEFT), duration: 100 + $i);
        }
        $this->send('a', '2026-12-06 08:59:59', duration: 5000);
        $this->log->flush();

        $row = $this->board(1)->rows(['a'], $now)['a'];

        self::assertSame([20, 1], [$row['calls'], $row['failures']]);
        self::assertSame([1, 0, 0, 0, 0, 1, 1, 0, 0, 0, 0, 17], $row['sparkline']);
        self::assertSame(116, $row['p95'], 'the 19th of 20 durations, the send of the hour before left out');

        self::assertSame([1 => ['ok' => 1], 29 => ['ok' => 1], 30 => ['partner_failure' => 1], 59 => ['ok' => 17]], $this->board(1)->partner('a', $now)['minutes']);
    }

    public function testRefusedCredentialsAreThoseOfAPartnerThatHasNotAnsweredSince(): void
    {
        $this->send('a', '-10 minutes');
        $this->send('a', '-5 minutes', Category::Auth, 401);
        $this->send('b', '-10 minutes', Category::Auth, 401);
        $this->send('b', '-5 minutes');
        $this->send('c', '-1 hour', Category::Auth, 401);
        $this->log->flush();

        $checks = [];
        foreach ($this->checks(3)->all() as $check) {
            $checks[$check->id] = $check->status;
        }

        self::assertSame(HealthCheck::CRITICAL, $checks['credentials.a']);
        self::assertSame(HealthCheck::OK, $checks['credentials.b'], 'it answered since');
        self::assertSame(HealthCheck::OK, $checks['credentials.c'], 'refused more than 15 minutes ago');
    }

    public function testMorePartnersTakeNoMoreQueries(): void
    {
        foreach (range('a', 'h') as $partner) {
            $this->send($partner, '-10 minutes');
            $this->send($partner, '-5 minutes', Category::Auth, 401);
        }
        $this->log->flush();

        self::assertSame($this->queries(fn () => $this->checks(1)->all()), $this->queries(fn () => $this->checks(8)->all()));
        self::assertSame(
            $this->queries(fn () => $this->board(1)->partners(new \DateTimeImmutable())),
            $this->queries(fn () => $this->board(8)->partners(new \DateTimeImmutable())),
        );
        self::assertSame($this->queries(fn () => $this->sections(1)), $this->queries(fn () => $this->sections(8)));
    }

    public function testTheSectionsAreReadAgainAfterAReset(): void
    {
        $section = $this->section(1);
        self::assertSame([], $section->section('a')?->issues);

        $this->send('a', '-1 minute', Category::Rejected, 422);
        $this->log->flush();
        $section->reset();

        self::assertCount(1, $section->section('a')->issues ?? []);
    }

    public function testTheSendsPageTakesThe95thPercentileFromTheDatabase(): void
    {
        foreach (range(1, 20) as $i) {
            $this->send('a', \sprintf('-%d minutes', $i), duration: $i * 10);
        }
        $this->send('b', '-1 minute', duration: 70);
        $this->log->flush();
        $groups = new SendGroups($this->board(2), $this->connection);

        foreach ([SendGroups::BY_ENDPOINT, SendGroups::BY_CAUSE] as $by) {
            $before = $this->counter->queries;
            $found = $groups->groups([], $by, 10, 0);
            $p95 = [];
            foreach ($found as $group) {
                $p95[$group->key] = $group->p95;
                foreach ($group->items as $item) {
                    $p95[$group->key.' › '.$item->partner] = $item->p95;
                }
            }

            if (SendGroups::BY_ENDPOINT === $by) {
                self::assertSame(['a GET /contacts' => 190, 'a GET /contacts › a' => 190, 'b GET /contacts' => 70, 'b GET /contacts › b' => 70], $p95, 'The 19th of 20 sorted durations, per group and per line.');
            } else {
                self::assertSame(['' => 190, ' › a' => 190, ' › b' => 70], $p95, 'Without a cause, both partners share the group and keep a line each.');
            }
            self::assertSame(4, $this->counter->queries - $before, 'Keys, counts, percentiles, errors.');
        }
    }

    public function testTheOpenProblemsAreCountedOnceForTheMenuAndThePage(): void
    {
        $this->send('a', '-1 minute', Category::Rejected, 422);
        $this->log->flush();
        $board = $this->board(1);

        self::assertSame(1, $this->queries(static function () use ($board): void {
            $board->openProblemCount();
            $board->openProblemCount();
        }));
        self::assertSame(1, $board->openProblemCount());

        $this->send('a', '-1 minute', Category::PartnerFailure, 500);
        $this->log->flush();
        $board->reset();
        self::assertSame(2, $board->openProblemCount(), 'A new request counts again.');
    }

    private function queries(callable $read): int
    {
        $before = $this->counter->queries;
        $read();

        return $this->counter->queries - $before;
    }

    private function sections(int $count): void
    {
        $section = $this->section($count);
        foreach ($section->partnerKeys() as $key) {
            self::assertNotSame([], $section->section($key)->issues ?? []);
        }
    }

    private function section(int $count): SignalboxPartnerSection
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/');
        $names = \array_slice(range('a', 'h'), 0, $count);

        return new SignalboxPartnerSection($this->board($count), $urls, new IdentityTranslator(), array_combine($names, $names));
    }

    private function board(int $count): Board
    {
        return new Board($this->connection, $this->registry($count));
    }

    private function checks(int $count): HealthChecks
    {
        return new HealthChecks($this->connection, $this->registry($count));
    }

    private function registry(int $count): PartnerRegistry
    {
        $settings = ['base_uri' => 'https://crm.example', 'timeout' => null, 'auth_type' => 'none', 'expires_at' => null, 'bodies' => 'none', 'request_id_header' => null, 'health_path' => null, 'message_paths' => [], 'code_paths' => [], 'renew_before' => 60];

        return new PartnerRegistry(array_fill_keys(\array_slice(range('a', 'h'), 0, $count), $settings), new ServiceLocator([]), (new \ReflectionClass(PartnerClientFactory::class))->newInstanceWithoutConstructor());
    }

    private function send(string $partner, string $at, ?Category $category = null, int $status = 200, int $duration = 120): void
    {
        $this->log->record(new Send(
            id: bin2hex(random_bytes(8)),
            partner: $partner,
            channel: 'http',
            method: 'GET',
            url: 'https://crm.example/contacts',
            endpoint: '/contacts',
            status: $status,
            category: $category,
            errorCode: null,
            errorMessage: null === $category ? null : 'failed',
            durationMs: $duration,
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable($at),
        ));
    }
}
