<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Log;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Signalbox\File\PartnerFilesystem;
use Signalbox\Log\BlockedAddresses;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Files;
use Signalbox\Log\Messages;
use Signalbox\Log\Outcomes;
use Signalbox\Log\ProblemOpened;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Switchyard\Contracts\Outcome\DeferredOutcome;
use Switchyard\Contracts\Outcome\OutcomeKind;
use Switchyard\Contracts\Outcome\OutcomeStatus;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Signal\SignalEvent;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class OutcomesTest extends TestCase
{
    private Connection $connection;
    private Outcomes $outcomes;
    private DbalSendLog $log;
    /** @var list<SignalEvent> */
    private array $signals = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $events = new EventDispatcher();
        $events->addListener(SignalEvent::class, function (SignalEvent $signal): void {
            $this->signals[] = $signal;
        });
        $problems = new Problems($this->connection);
        $opened = new ProblemOpened($events);
        $this->log = new DbalSendLog($this->connection, $problems, $opened);
        $this->outcomes = new Outcomes($this->connection, $problems, $opened, new Messages($this->connection, $problems, $opened), new BlockedAddresses($this->connection), ['crm_api' => 'crm'], ['carrier_sftp' => 'carrier']);
    }

    public function testAckLinesOfADroppedFileSumUpOnItsSend(): void
    {
        $storage = new PartnerFilesystem(new Filesystem(new InMemoryFilesystemAdapter()), 'carrier_sftp', $this->log, new Files($this->connection));
        $storage->write('outbox/orders-123.csv.part', "1;AB\n2;CD\n");
        $storage->move('outbox/orders-123.csv.part', 'outbox/orders-123.csv');
        $move = $this->connection->fetchOne("SELECT id FROM signalbox_send WHERE method = 'MOVE'");

        $reception = new ObjectReference('tollbooth', 'reception', '42');
        self::assertSame($move, $this->outcomes->record(new DeferredOutcome('carrier', 'orders-123.csv', OutcomeStatus::Succeeded, evidence: $reception, kind: OutcomeKind::File, item: '1')));
        $refused = new DeferredOutcome('carrier', 'orders-123.csv', OutcomeStatus::Failed, true, 'unknown sku', 'E042', $reception, kind: OutcomeKind::File, item: '2');
        $this->outcomes->record($refused);
        $this->outcomes->record($refused);

        self::assertEquals(2, $this->connection->fetchOne('SELECT COUNT(*) FROM signalbox_outcome'), 'a replayed reception adds nothing');
        self::assertSame('partial', $this->connection->fetchOne('SELECT outcome FROM signalbox_send WHERE id = ?', [$move]));
        self::assertSame($this->connection->fetchOne('SELECT id FROM signalbox_problem'), $this->connection->fetchOne('SELECT problem_id FROM signalbox_send WHERE id = ?', [$move]), 'the send links to the problem its refusal opened');
        self::assertSame(['rejected', 'E042'], $this->connection->fetchNumeric('SELECT category, error_code FROM signalbox_problem') ?: []);
        self::assertCount(1, $this->signals, 'the refused line opened a problem');
        self::assertStringContainsString('2: unknown sku', $this->signals[0]->message);
    }

    public function testAHardBounceMarksTheMessageAndBlocksTheAddressOnly(): void
    {
        $this->log->record(new Send('01-mail', 'smtp', 'mail', 'MAIL', 'mail:invoice', 'invoice', null, null, null, null, 0, 1, null, new \DateTimeImmutable('-10 minutes')));
        $this->log->flush();
        $messages = new Messages($this->connection, new Problems($this->connection));
        $messages->open('01-mail', ['jean@exemple.fr', 'marie@exemple.fr'], 'Invoice', 'invoice', [], Messages::QUEUED, null, null);
        $messages->sent('01-mail', 'abc123@demo.test', 1200, 30);

        $this->outcomes->record(new DeferredOutcome('brevo', '<abc123@demo.test>', OutcomeStatus::Failed, true, 'mailbox does not exist', 'hard_bounce', recipient: 'marie@exemple.fr'));
        $this->outcomes->record(new DeferredOutcome('brevo', 'abc123@demo.test', OutcomeStatus::Progress, kind: OutcomeKind::Message));

        self::assertSame('bounced', $this->connection->fetchOne('SELECT status FROM signalbox_message'), 'a late progress does not move a bounced message back');
        self::assertSame(['marie@exemple.fr'], (new BlockedAddresses($this->connection))->blocked(['jean@exemple.fr', 'marie@exemple.fr']));
        self::assertSame('failed', $this->connection->fetchOne('SELECT outcome FROM signalbox_send'));
    }

    public function testAnOutcomeForNoKnownSendIsKeptUnmatched(): void
    {
        self::assertNull($this->outcomes->record(new DeferredOutcome('carrier', 'orders-999.csv', OutcomeStatus::Succeeded, kind: OutcomeKind::File)));
        self::assertNull($this->outcomes->record(new DeferredOutcome('crm', 'job-1', OutcomeStatus::Succeeded, kind: OutcomeKind::Call)));

        self::assertEquals(2, $this->connection->fetchOne('SELECT COUNT(*) FROM signalbox_outcome WHERE send_id IS NULL'));
        self::assertSame([], $this->signals);
    }
}
