<?php

declare(strict_types=1);

namespace Signalbox\Message;

use Signalbox\Context\CurrentCause;
use Signalbox\Context\SendContext;
use Signalbox\Log\BlockedAddresses;
use Signalbox\Log\Messages;
use Signalbox\Log\Send;
use Signalbox\Log\SendLogInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Notifier\Event\FailedMessageEvent;
use Symfony\Component\Notifier\Event\MessageEvent;
use Symfony\Component\Notifier\Event\SentMessageEvent;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Uid\Uuid;

/**
 * Logs the SMS and chat messages the application sends through Symfony Notifier, without any change to
 * its code. A message is logged when it is actually sent (by the worker, when Notifier goes through
 * Messenger); its partner is the transport.
 *
 * @internal
 */
final class NotifierListener implements EventSubscriberInterface
{
    /** @var \WeakMap<MessageInterface, string> */
    private \WeakMap $ids;

    public function __construct(
        private readonly SendLogInterface $log,
        private readonly Messages $messages,
        private readonly BlockedAddresses $blocked,
        private readonly ?SendContext $context = null,
        private readonly ?CurrentCause $cause = null,
    ) {
        $this->ids = new \WeakMap();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class => ['onMessage', -128],
            SentMessageEvent::class => 'onSent',
            FailedMessageEvent::class => 'onFailed',
        ];
    }

    public function onMessage(MessageEvent $event): void
    {
        if ($event->isQueued()) {
            return;
        }

        $message = $event->getMessage();
        $id = Uuid::v7()->toRfc4122();
        $this->ids[$message] = $id;
        $recipient = $message->getRecipientId();
        $channel = self::channel($message);
        $held = null !== $recipient && [] !== $this->blocked->blocked([$recipient]);

        [$cause, $work, $origin] = $this->cause?->now() ?? [null, null, null];
        $this->log->record(new Send(
            id: $id,
            partner: self::partner($message->getTransport() ?? $channel),
            channel: $channel,
            method: strtoupper($channel),
            url: $channel.':'.($recipient ?? ''),
            endpoint: $channel,
            status: null,
            category: null,
            errorCode: null,
            errorMessage: null,
            durationMs: 0,
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable(),
            cause: $cause,
            tags: $this->context?->current() ?? [],
            work: $work,
            origin: $origin,
        ));
        $this->log->flush();

        $this->messages->open($id, null !== $recipient ? [$recipient] : [], mb_substr($message->getSubject(), 0, 300), null, [], $held ? Messages::HELD : Messages::SENDING, null, null);

        // A blocked number is recorded as held; Notifier has no way to drop it, so the host's sender
        // decides: Signalbox only says so (no reputation to protect as with mail).
        if ($held) {
            $this->blocked->held([(string) $recipient], $id);
        }
    }

    public function onSent(SentMessageEvent $event): void
    {
        $sent = $event->getMessage();
        $id = $this->ids[$sent->getOriginalMessage()] ?? null;
        if (null === $id) {
            return;
        }

        $this->messages->sent($id, $sent->getMessageId(), null, $this->duration($id));
    }

    public function onFailed(FailedMessageEvent $event): void
    {
        $message = $event->getMessage();
        $id = $this->ids[$message] ?? null;
        if (null === $id) {
            return;
        }

        $error = $event->getError();
        $channel = self::channel($message);
        $this->messages->failed(new Send(
            id: $id,
            partner: self::partner($message->getTransport() ?? $channel),
            channel: $channel,
            method: strtoupper($channel),
            url: $channel.':',
            endpoint: $channel,
            status: Messages::status($error),
            category: Messages::category($error),
            errorCode: null,
            errorMessage: mb_substr($error->getMessage(), 0, 1000),
            durationMs: $this->duration($id),
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable(),
        ), $this->duration($id));
    }

    private function duration(string $id): int
    {
        $started = $this->messages->startedAt($id);

        return null === $started ? 0 : max(0, (int) round(((float) (new \DateTimeImmutable())->format('U.u') - (float) $started->format('U.u')) * 1000));
    }

    private static function channel(MessageInterface $message): string
    {
        return $message instanceof SmsMessage ? 'sms' : 'chat';
    }

    private static function partner(string $transport): string
    {
        $name = trim(strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $transport) ?? ''), '_');

        return '' === $name ? 'notifier' : mb_substr($name, 0, 64);
    }
}
