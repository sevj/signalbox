<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Log;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Error\Category;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Maintenance;
use Signalbox\Log\ProblemOpened;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Switchyard\Contracts\Signal\SignalEvent;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ProblemsTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;
    private int $sequence = 0;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testFailuresOfTheSameKindAreOneProblem(): void
    {
        $this->send('10:00', Category::Rejected, 400, 'INVALID_EMAIL_ADDRESS', 'Email: invalid: a@b');
        $this->send('10:05', Category::Rejected, 400, 'INVALID_EMAIL_ADDRESS', 'Email: invalid: c@d');
        $this->send('10:06', Category::PartnerFailure, 503, null, 'Service Unavailable');
        $this->send('10:07', null, 201);
        $this->log->flush();

        $problems = $this->connection->fetchAllAssociative('SELECT category, occurrences, first_seen, last_seen, last_message FROM signalbox_problem ORDER BY first_seen');

        self::assertCount(2, $problems);
        self::assertSame(['rejected', 2, '2026-11-29 10:00:00', '2026-11-29 10:05:00', 'Email: invalid: c@d'], array_values(array_map(static fn (mixed $v): mixed => is_numeric($v) && !\is_string($v) ? (int) $v : $v, $problems[0])));
        self::assertSame(3, $this->countRows('SELECT count(*) FROM signalbox_send WHERE problem_id IS NOT NULL'));
    }

    public function testAProblemQuietLongEnoughIsResolvedAndAFailureOpensANewOne(): void
    {
        $this->send('10:00', Category::Auth, 401, 'invalid_token', 'Session expired');
        $this->log->flush();

        $maintenance = new Maintenance($this->connection, new Problems($this->connection), 1800);
        self::assertSame(0, $maintenance->run($this->at('10:20'))['resolved']);
        self::assertSame(1, $maintenance->run($this->at('10:31'))['resolved']);

        $this->send('10:40', Category::Auth, 401, 'invalid_token', 'Session expired');
        $this->log->flush();

        self::assertSame(2, $this->countRows('SELECT count(*) FROM signalbox_problem'));
        self::assertSame(1, $this->countRows('SELECT count(*) FROM signalbox_problem WHERE open_key IS NOT NULL'));
    }

    public function testOpeningAProblemSendsASignalOnce(): void
    {
        $signals = [];
        $events = new EventDispatcher();
        $events->addListener(SignalEvent::class, static function (SignalEvent $signal) use (&$signals): void {
            $signals[] = $signal;
        });
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection), new ProblemOpened($events));

        $this->send('10:00', Category::PartnerFailure, 503, null, 'Service Unavailable');
        $this->send('10:01', Category::PartnerFailure, 503, null, 'Service Unavailable');
        $this->log->flush();

        self::assertCount(1, $signals);
        self::assertSame('signalbox.problem.opened', $signals[0]->type);
        self::assertSame('signalbox', $signals[0]->subject->product);
        self::assertSame(['partner' => 'crm', 'category' => 'partner_failure', 'endpoint' => 'POST /contacts', 'status' => '503', 'code' => ''], $signals[0]->attributes);
    }

    public function testSuccessesArePrunedBeforeFailures(): void
    {
        $this->send('10:00', null, 200);
        $this->send('10:01', Category::Quota, 429, null, 'Too many requests');
        $this->log->flush();

        $done = (new Maintenance($this->connection, new Problems($this->connection), 1800, 24, 30))->run($this->at('10:00')->modify('+2 days'));

        self::assertSame(1, $done['pruned_sends']);
        self::assertSame(['quota'], $this->connection->fetchFirstColumn('SELECT category FROM signalbox_send'));
    }

    private function send(string $time, ?Category $category, ?int $status, ?string $code = null, ?string $message = null): void
    {
        $this->log->record(new Send(
            id: \sprintf('00000000-0000-7000-8000-%012d', ++$this->sequence),
            partner: 'crm',
            channel: 'http',
            method: 'POST',
            url: 'https://crm.example/contacts',
            endpoint: '/contacts',
            status: $status,
            category: $category,
            errorCode: $code,
            errorMessage: $message,
            durationMs: 120,
            attempts: 1,
            requestId: null,
            sentAt: $this->at($time),
        ));
    }

    private function countRows(string $sql): int
    {
        $count = $this->connection->fetchOne($sql);

        return is_numeric($count) ? (int) $count : -1;
    }

    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-29 '.$time.':00', new \DateTimeZone('UTC'));
    }
}
