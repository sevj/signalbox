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
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Uid\Uuid;

/**
 * Logs the mails the application sends through Symfony Mailer, without any change to its code: each
 * mail becomes a send of the "mail" channel, its partner the transport. A header ties the mail queued
 * by the application to the one the worker sends. Mails to blocked addresses are held.
 *
 * @internal
 */
final readonly class MailListener implements EventSubscriberInterface
{
    public const string HEADER = 'X-Signalbox-Send';

    public function __construct(
        private SendLogInterface $log,
        private Messages $messages,
        private BlockedAddresses $blocked,
        private ?SendContext $context = null,
        private ?CurrentCause $cause = null,
        private bool $keepBodies = false,
        private int $bodyDays = 7,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Late: after the host's own listeners changed the message.
        return [
            MessageEvent::class => ['onMessage', -128],
            SentMessageEvent::class => 'onSent',
            FailedMessageEvent::class => 'onFailed',
        ];
    }

    public function onMessage(MessageEvent $event): void
    {
        $message = $event->getMessage();
        if (!$message instanceof Message) {
            return;
        }

        $headers = $message->getHeaders();
        $id = $headers->getHeaderBody(self::HEADER);
        $known = \is_string($id) && $this->messages->exists($id);
        if (!\is_string($id) || !$known) {
            $id = Uuid::v7()->toRfc4122();
            $headers->remove(self::HEADER);
            $headers->addTextHeader(self::HEADER, $id);
        }

        $recipients = array_values(array_map(static fn (Address $address): string => $address->getAddress(), $event->getEnvelope()->getRecipients()));
        $held = $this->blocked->blocked($recipients);
        $kept = array_values(array_diff($recipients, $held));

        if ([] !== $held) {
            $this->blocked->held($held, $id);
            if ([] !== $kept) {
                $event->getEnvelope()->setRecipients(array_map(static fn (string $address): Address => new Address($address), $kept));
                if ($message instanceof Email) {
                    $this->dropRecipients($message, $held);
                }
            } else {
                $event->reject();
            }
        }

        $status = match (true) {
            [] === $kept => Messages::HELD,
            $event->isQueued() => Messages::QUEUED,
            default => Messages::SENDING,
        };
        $detail = [] !== $held ? 'held: '.implode(', ', $held) : null;

        if ($known) {
            $this->messages->progress($id, $status, $detail);

            return;
        }

        $email = $message instanceof Email ? $message : null;
        $template = self::template($message);
        [$cause, $work, $origin] = $this->cause?->now() ?? [null, null, null];
        $this->log->record(new Send(
            id: $id,
            partner: self::partner($event->getTransport()),
            channel: 'mail',
            method: 'MAIL',
            url: 'mail:'.($template ?? self::subject($email) ?? ''),
            endpoint: $template ?? 'mail',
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

        $this->messages->open(
            $id,
            $recipients,
            self::subject($email),
            $template,
            self::attachments($email),
            $status,
            $this->keepBodies ? self::body($email) : null,
            $this->keepBodies ? new \DateTimeImmutable('+'.$this->bodyDays.' days') : null,
            $detail,
        );
    }

    public function onSent(SentMessageEvent $event): void
    {
        $sent = $event->getMessage();
        $id = self::idOf($sent->getOriginalMessage());
        if (null === $id) {
            return;
        }

        $this->messages->sent($id, $sent->getMessageId(), \strlen($sent->toString()), $this->duration($id));
    }

    public function onFailed(FailedMessageEvent $event): void
    {
        $id = self::idOf($event->getMessage());
        if (null === $id) {
            return;
        }

        $error = $event->getError();
        $message = $event->getMessage();
        $template = self::template($message);
        $this->messages->failed(new Send(
            id: $id,
            partner: 'mail',
            channel: 'mail',
            method: 'MAIL',
            url: 'mail:'.($template ?? ''),
            endpoint: $template ?? 'mail',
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

    /**
     * @param list<string> $held
     */
    private function dropRecipients(Email $email, array $held): void
    {
        $blocked = array_map(BlockedAddresses::normalize(...), $held);
        $email->to(...self::keep($email->getTo(), $blocked));
        $email->cc(...self::keep($email->getCc(), $blocked));
        $email->bcc(...self::keep($email->getBcc(), $blocked));
    }

    /**
     * @param array<Address> $addresses
     * @param list<string>   $blocked   normalized
     *
     * @return list<Address>
     */
    private static function keep(array $addresses, array $blocked): array
    {
        $kept = [];
        foreach ($addresses as $address) {
            if (!\in_array(BlockedAddresses::normalize($address->getAddress()), $blocked, true)) {
                $kept[] = $address;
            }
        }

        return $kept;
    }

    private static function idOf(RawMessage $message): ?string
    {
        if (!$message instanceof Message) {
            return null;
        }
        $id = $message->getHeaders()->getHeaderBody(self::HEADER);

        return \is_string($id) && '' !== $id ? $id : null;
    }

    private static function partner(string $transport): string
    {
        $name = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $transport) ?? 'mail');

        return '' === trim($name, '_') ? 'mail' : mb_substr(trim($name, '_'), 0, 64);
    }

    private static function template(RawMessage $message): ?string
    {
        foreach (['getHtmlTemplate', 'getTextTemplate'] as $method) {
            if (method_exists($message, $method)) {
                $template = $message->{$method}();
                if (\is_string($template) && '' !== $template) {
                    return $template;
                }
            }
        }

        return null;
    }

    private static function subject(?Email $email): ?string
    {
        return $email?->getSubject();
    }

    /**
     * @return list<array{name: string, size: int|null}>
     */
    private static function attachments(?Email $email): array
    {
        if (null === $email) {
            return [];
        }

        $list = [];
        foreach ($email->getAttachments() as $part) {
            $body = $part->getBody();
            $list[] = ['name' => $part->getFilename() ?? 'attachment', 'size' => \strlen($body)];
        }

        return $list;
    }

    private static function body(?Email $email): ?string
    {
        $body = $email?->getHtmlBody() ?? $email?->getTextBody();
        if (\is_resource($body)) {
            $body = stream_get_contents($body);
        }

        return \is_string($body) ? mb_strcut($body, 0, 65536) : null;
    }
}
