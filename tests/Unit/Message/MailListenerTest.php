<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Message;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Log\BlockedAddresses;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Messages;
use Signalbox\Log\ProblemOpened;
use Signalbox\Log\Problems;
use Signalbox\Log\SignalboxSchema;
use Signalbox\Message\MailListener;
use Switchyard\Contracts\Signal\SignalEvent;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Email;

final class MailListenerTest extends TestCase
{
    private Connection $connection;
    private EventDispatcher $events;
    private BlockedAddresses $blocked;
    /** @var list<SignalEvent> */
    private array $signals = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $problems = new Problems($this->connection);
        $this->blocked = new BlockedAddresses($this->connection);
        $this->events = new EventDispatcher();
        $opened = new ProblemOpened($this->events);
        $this->events->addSubscriber(new MailListener(new DbalSendLog($this->connection, $problems, $opened), new Messages($this->connection, $problems, $opened), $this->blocked));
        $this->events->addListener(SignalEvent::class, function (SignalEvent $signal): void {
            $this->signals[] = $signal;
        });
    }

    public function testASentMailIsLoggedWithItsDetails(): void
    {
        (new NullTransport($this->events))->send($this->mail()->attach('PDF', 'facture.pdf'));

        $send = $this->connection->fetchAssociative('SELECT channel, partner, category FROM signalbox_send');
        self::assertSame(['channel' => 'mail', 'partner' => 'null', 'category' => null], $send);

        $message = $this->connection->fetchAssociative('SELECT recipients, subject, status, attachments FROM signalbox_message');
        self::assertIsArray($message);
        self::assertSame('["jean@exemple.fr","marie@exemple.fr"]', $message['recipients']);
        self::assertSame('Votre facture', $message['subject']);
        self::assertSame('sent', $message['status']);
        self::assertSame('[{"name":"facture.pdf","size":3}]', $message['attachments']);
    }

    public function testABlockedAddressIsHeldAndTheOthersStillGetTheMail(): void
    {
        $this->blocked->block('Marie@exemple.fr', 'mail', BlockedAddresses::HARD_BOUNCE, '550 user unknown');

        $sent = (new NullTransport($this->events))->send($this->mail());

        self::assertInstanceOf(SentMessage::class, $sent);
        self::assertSame(['jean@exemple.fr'], array_map(static fn ($a): string => $a->getAddress(), $sent->getEnvelope()->getRecipients()));
        self::assertEquals(1, $this->connection->fetchOne('SELECT held FROM signalbox_blocked_address'));
    }

    public function testAMailToBlockedAddressesOnlyIsNotSent(): void
    {
        $this->blocked->block('jean@exemple.fr', 'mail', BlockedAddresses::OPERATOR);
        $this->blocked->block('marie@exemple.fr', 'mail', BlockedAddresses::COMPLAINT);

        self::assertNull((new NullTransport($this->events))->send($this->mail()));
        self::assertSame('held', $this->connection->fetchOne('SELECT status FROM signalbox_message'));
    }

    public function testAFailedMailIsAProblem(): void
    {
        $failing = new class($this->events) extends AbstractTransport {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Connection could not be established with host "smtp.exemple.fr:587"');
            }

            public function __toString(): string
            {
                return 'smtp://smtp.exemple.fr';
            }
        };

        try {
            $failing->send($this->mail());
            self::fail('The transport must throw.');
        } catch (TransportException) {
        }

        self::assertSame('network', $this->connection->fetchOne('SELECT category FROM signalbox_send'));
        self::assertSame('failed', $this->connection->fetchOne('SELECT status FROM signalbox_message'));
        self::assertEquals(1, $this->connection->fetchOne('SELECT occurrences FROM signalbox_problem'));

        self::assertCount(1, $this->signals, 'the failed mail opened a problem: the alerting product hears of it');
        self::assertSame(ProblemOpened::TYPE, $this->signals[0]->type);
        self::assertSame('network', $this->signals[0]->attributes['category']);
        self::assertSame('MAIL mail', $this->signals[0]->attributes['endpoint']);

        try {
            $failing->send($this->mail());
        } catch (TransportException) {
        }
        self::assertCount(1, $this->signals, 'a second failure joins the open problem without a new signal');
    }

    private function mail(): Email
    {
        return (new Email())->from('factures@demo.test')->to('jean@exemple.fr', 'marie@exemple.fr')->subject('Votre facture')->text('Bonjour');
    }
}
