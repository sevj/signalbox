<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Outbound;
use Signalbox\File\PartnerFilesystem;
use Signalbox\Log\BlockedAddresses;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Files;
use Signalbox\Log\Messages;
use Signalbox\Log\Outcomes;
use Signalbox\Log\ProblemOpened;
use Signalbox\Log\Problems;
use Signalbox\Log\SignalboxSchema;
use Switchyard\Contracts\Outcome\DeferredOutcome;
use Switchyard\Contracts\Outcome\OutcomeKind;
use Switchyard\Contracts\Outcome\OutcomeStatus;

final class OutboundTest extends TestCase
{
    private Connection $connection;
    private PartnerFilesystem $carrier;
    private Outcomes $outcomes;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $problems = new Problems($this->connection);
        $log = new DbalSendLog($this->connection, $problems);
        $this->carrier = new PartnerFilesystem(new Filesystem(new InMemoryFilesystemAdapter()), 'carrier_sftp', $log, new Files($this->connection));
        $this->outcomes = new Outcomes($this->connection, $problems, new ProblemOpened(), new Messages($this->connection, $problems), new BlockedAddresses($this->connection), [], ['carrier_sftp' => 'carrier']);
    }

    public function testAFileWrittenThenRenamedIsOneDropWaitingForItsAnswerThenLate(): void
    {
        $this->carrier->write('outbox/orders-1.csv.part', "1;AB\n");
        $this->carrier->move('outbox/orders-1.csv.part', 'outbox/orders-1.csv');
        $outbound = $this->outbound('15 minutes');

        $drops = $outbound->drops('carrier_sftp', new \DateTimeImmutable('+5 minutes'));
        self::assertCount(1, $drops, 'the temporary file is no drop of its own');
        self::assertSame('outbox/orders-1.csv', $drops[0]['path']);
        self::assertSame(Outbound::WAITING, $drops[0]['answer']);

        $later = new \DateTimeImmutable('+20 minutes');
        self::assertSame(Outbound::LATE, $outbound->drops('carrier_sftp', $later)[0]['answer']);
        self::assertSame(1, $outbound->late($later));
        self::assertSame(1, $outbound->channel('carrier_sftp', $later)['late']);
    }

    public function testTheAnswerOfThePartnerSettlesTheDrop(): void
    {
        $this->carrier->write('outbox/orders-2.csv', "1;AB\n2;CD\n");
        $this->outcomes->record(new DeferredOutcome('carrier', 'orders-2.csv', OutcomeStatus::Succeeded, kind: OutcomeKind::File, item: '1'));

        self::assertSame(Outbound::ANSWERED, $this->outbound('15 minutes')->drops('carrier_sftp', new \DateTimeImmutable('+1 hour'))[0]['answer']);

        $this->outcomes->record(new DeferredOutcome('carrier', 'orders-2.csv', OutcomeStatus::Failed, true, 'unknown sku', kind: OutcomeKind::File, item: '2'));

        self::assertSame(Outbound::PARTIAL, $this->outbound('15 minutes')->drops('carrier_sftp', new \DateTimeImmutable('+1 hour'))[0]['answer']);
    }

    public function testAChannelThatExpectsNoAnswerWaitsForNothing(): void
    {
        $this->carrier->write('outbox/orders-3.csv', "1;AB\n");
        $outbound = $this->outbound(null);
        $now = new \DateTimeImmutable('+2 days');

        self::assertSame(Outbound::NONE, $outbound->drops('carrier_sftp', $now)[0]['answer']);
        self::assertSame(0, $outbound->late($now));
    }

    public function testAnAnswerThatMatchesNoDropIsKeptAsAnOrphan(): void
    {
        $this->outcomes->record(new DeferredOutcome('carrier', 'orders-999.csv', OutcomeStatus::Failed, true, 'unknown file', kind: OutcomeKind::File, item: '1'));

        $orphans = $this->outbound('15 minutes')->orphans('carrier_sftp');

        self::assertCount(1, $orphans);
        self::assertSame(['orders-999.csv', '1', 'failed', 'unknown file'], [$orphans[0]['reference'], $orphans[0]['item'], $orphans[0]['status'], $orphans[0]['reason']]);
    }

    public function testTheChannelCountsTheDropsOfTheDay(): void
    {
        $this->carrier->write('outbox/a.csv', 'a');
        $this->carrier->write('outbox/b.csv', 'b');

        $channel = $this->outbound('15 minutes')->channel('carrier_sftp', new \DateTimeImmutable('+1 minute'));

        self::assertSame(['carrier', 2, 0, 2], [$channel['partner'], $channel['drops'], $channel['failures'], $channel['waiting']]);
        self::assertNotNull($channel['last']);
    }

    private function outbound(?string $answerWithin): Outbound
    {
        return new Outbound($this->connection, ['carrier_sftp' => ['storage' => 'demo.carrier_storage', 'partner_key' => 'carrier', 'answer_within' => $answerWithin]]);
    }
}
