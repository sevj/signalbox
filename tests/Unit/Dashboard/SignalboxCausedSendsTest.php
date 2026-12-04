<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Suite\SignalboxCausedSends;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Reference\ObjectReference;

final class SignalboxCausedSendsTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        new SignalboxSchema($this->connection)->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testEveryChannelSentUnderExactlyThatCauseNewestFirst(): void
    {
        $step = 'fluxx:step:42/notify';
        $this->send('01-old-call', 'http', $step, '-3 hours');
        $this->send('02-mail', 'mail', $step, '-2 hours');
        $this->send('03-file', 'file', $step, '-1 hour');
        $this->send('04-same-second-a', 'http', $step, $second = new \DateTimeImmutable('-1 minute'));
        $this->send('04-same-second-b', 'http', $step, $second);
        $this->send('05-other-step', 'http', 'fluxx:step:42/notify-again', '-1 minute');
        $this->send('06-the-run', 'http', 'fluxx:run:42', '-1 minute');
        $this->send('07-no-cause', 'http', null, '-1 minute');
        $this->log->flush();

        $caused = new SignalboxCausedSends($this->connection)->causedBy(ObjectReference::fromString($step));

        self::assertSame(
            ['signalbox:send:04-same-second-b', 'signalbox:send:04-same-second-a', 'signalbox:send:03-file', 'signalbox:send:02-mail', 'signalbox:send:01-old-call'],
            array_map(static fn (ObjectReference $reference): string => (string) $reference, $caused),
            'neither the run nor a step whose code starts the same, sends within one second by their id',
        );
    }

    public function testTheLimitKeepsTheNewest(): void
    {
        foreach (['01', '02', '03'] as $i => $id) {
            $this->send($id, 'http', 'headway:execution:7', '-'.(3 - $i).' minutes');
        }
        $this->log->flush();

        self::assertSame(['signalbox:send:03', 'signalbox:send:02'], array_map('strval', new SignalboxCausedSends($this->connection)->causedBy(ObjectReference::fromString('headway:execution:7'), 2)));
        self::assertSame([], new SignalboxCausedSends($this->connection)->causedBy(ObjectReference::fromString('headway:execution:7'), 0));
    }

    public function testSeveralCausesAreAnsweredTogetherAsTheyAreOneByOne(): void
    {
        foreach (['01' => 'fluxx:step:1/a', '02' => 'fluxx:step:1/b', '03' => 'fluxx:step:1/a', '04' => 'fluxx:step:1/a'] as $id => $cause) {
            $this->send($id, 'http', $cause, '-'.(10 - (int) $id).' minutes');
        }
        $this->log->flush();
        $sends = new SignalboxCausedSends($this->connection);
        $causes = array_map(ObjectReference::fromString(...), ['fluxx:step:1/a', 'fluxx:step:1/b', 'fluxx:run:1']);

        $started = $sends->causedByEach($causes, 2);

        self::assertSame(['signalbox:send:04', 'signalbox:send:03'], array_map('strval', $started['fluxx:step:1/a']));
        self::assertEquals($sends->causedBy($causes[1], 2), $started['fluxx:step:1/b']);
        self::assertArrayNotHasKey('fluxx:run:1', $started);
    }

    public function testAnUnknownCauseHasNothing(): void
    {
        $this->send('01', 'http', 'tollbooth:call:1', '-1 minute');
        $this->log->flush();

        self::assertSame([], new SignalboxCausedSends($this->connection)->causedBy(ObjectReference::fromString('tollbooth:call:2')));
    }

    public function testTheTablePrefixIsFollowed(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $tables = new Tables('ops_');
        new SignalboxSchema($connection, $tables)->apply();
        $connection->insert('ops_send', ['id' => '01', 'channel' => 'http', 'partner' => 'crm', 'method' => 'GET', 'url' => 'https://crm.test/', 'endpoint' => '/', 'duration_ms' => 1, 'attempts' => 1, 'cause' => 'tollbooth:reception:9', 'sent_at' => '2026-11-30 10:00:00']);

        self::assertSame(['signalbox:send:01'], array_map('strval', new SignalboxCausedSends($connection, $tables)->causedBy(ObjectReference::fromString('tollbooth:reception:9'))));
    }

    private function send(string $id, string $channel, ?string $cause, string|\DateTimeImmutable $at): void
    {
        $this->log->record(new Send($id, 'crm', $channel, 'POST', 'https://crm.test/contacts', '/contacts', 200, null, null, null, 10, 1, null, \is_string($at) ? new \DateTimeImmutable($at) : $at, $cause));
    }
}
