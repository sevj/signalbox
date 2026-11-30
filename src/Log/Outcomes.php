<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Signalbox\Error\Category;
use Switchyard\Contracts\Outcome\DeferredOutcome;
use Switchyard\Contracts\Outcome\OutcomeKind;
use Switchyard\Contracts\Outcome\OutcomeStatus;
use Symfony\Component\Uid\Uuid;

/**
 * What partners answer later about a send. Finds the send by the outcome's partner key and reference,
 * stores the outcome once, and sums the send's outcomes up: progress, succeeded, failed, or partial
 * when some items were accepted and others refused. A failed outcome is a failure of the partner: it
 * goes into the problems; a permanent one about a message's recipient blocks that address.
 *
 * @internal
 */
final readonly class Outcomes
{
    public const string PARTIAL = 'partial';

    private const array MESSAGE_CHANNELS = ['mail', 'sms', 'chat'];

    /**
     * @param array<string, string> $clients partner client name => partner key
     * @param array<string, string> $files   file partner name => partner key
     */
    public function __construct(
        private Connection $connection,
        private Problems $problems,
        private ProblemOpened $opened = new ProblemOpened(),
        private ?Messages $messages = null,
        private ?BlockedAddresses $blocked = null,
        private array $clients = [],
        private array $files = [],
        private readonly Tables $tables = new Tables(),
    ) {
    }

    /**
     * @return string|null the send it answers, null when none was found (the outcome is kept anyway)
     */
    public function record(DeferredOutcome $outcome): ?string
    {
        $key = $outcome->key();
        $known = $this->connection->fetchOne('SELECT send_id FROM '.$this->tables->outcome.' WHERE id = ?', [$key]);
        if (false !== $known) {
            return \is_string($known) ? $known : null;
        }

        $send = $this->find($outcome);
        $occurred = $outcome->occurredAt ?? new \DateTimeImmutable();
        $this->connection->insert($this->tables->outcome, [
            'id' => $key,
            'send_id' => $send['id'] ?? null,
            'partner' => $outcome->partner,
            'kind' => $outcome->kind?->value,
            'reference' => mb_substr($outcome->reference, 0, 255),
            'item' => null !== $outcome->item ? mb_substr($outcome->item, 0, 255) : null,
            'recipient' => null !== $outcome->recipient ? mb_substr($outcome->recipient, 0, 255) : null,
            'status' => $outcome->status->value,
            'permanent' => $outcome->permanent ? 1 : 0,
            'reason' => null !== $outcome->reason ? mb_substr($outcome->reason, 0, 2000) : null,
            'code' => null !== $outcome->code ? mb_substr($outcome->code, 0, 255) : null,
            'evidence' => null !== $outcome->evidence ? mb_substr((string) $outcome->evidence, 0, 255) : null,
            'occurred_at' => Problems::time($occurred),
            'received_at' => Problems::time(new \DateTimeImmutable()),
        ]);

        if (null === $send) {
            return null;
        }

        $this->connection->update($this->tables->send, ['outcome' => $this->summary($send['id']), 'outcome_at' => Problems::time($occurred)], ['id' => $send['id']]);

        if (\in_array($send['channel'], self::MESSAGE_CHANNELS, true)) {
            $this->messages?->outcome($send['id'], match ($outcome->status) {
                OutcomeStatus::Succeeded => Messages::DELIVERED,
                OutcomeStatus::Failed => Messages::BOUNCED,
                OutcomeStatus::Progress => Messages::SENT,
            }, self::detail($outcome), $outcome->status->isFinal());

            if ($outcome->permanent && null !== $outcome->recipient) {
                $this->blocked?->block($outcome->recipient, $send['channel'], BlockedAddresses::HARD_BOUNCE, $outcome->reason, 'signalbox', $send['id']);
            }
        }

        if (OutcomeStatus::Failed === $outcome->status) {
            $failure = new Send(
                id: Uuid::v7()->toRfc4122(),
                partner: $send['partner'],
                channel: $send['channel'],
                method: $send['method'],
                url: $send['url'],
                endpoint: $send['endpoint'],
                status: null,
                category: $outcome->permanent ? Category::Rejected : Category::PartnerFailure,
                errorCode: $outcome->code,
                errorMessage: self::detail($outcome),
                durationMs: 0,
                attempts: 1,
                requestId: null,
                sentAt: $occurred,
            );
            $problem = $this->problems->record($failure);
            $this->opened->tell($failure, $problem);
            if (null !== $problem) {
                $this->connection->executeStatement('UPDATE '.$this->tables->send.' SET problem_id = ? WHERE id = ? AND problem_id IS NULL', [$problem, $send['id']]);
            }
        }

        return $send['id'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function of(string $sendId): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM '.$this->tables->outcome.' WHERE send_id = ? ORDER BY occurred_at, item', [$sendId]);
    }

    /**
     * @return array{id: string, partner: string, channel: string, method: string, url: string, endpoint: string}|null
     */
    private function find(DeferredOutcome $outcome): ?array
    {
        $kinds = null !== $outcome->kind ? [$outcome->kind] : [OutcomeKind::Message, OutcomeKind::File, OutcomeKind::Call];
        foreach ($kinds as $kind) {
            $id = match ($kind) {
                OutcomeKind::Message => $this->message($outcome->reference),
                OutcomeKind::File => $this->file($outcome->partner, $outcome->reference),
                OutcomeKind::Call => $this->call($outcome->partner, $outcome->reference),
            };
            if (null === $id) {
                continue;
            }

            $row = $this->connection->fetchAssociative('SELECT id, partner, channel, method, url, endpoint FROM '.$this->tables->send.' WHERE id = ?', [$id]);
            if (false !== $row) {
                return [
                    'id' => self::text($row['id']),
                    'partner' => self::text($row['partner']),
                    'channel' => self::text($row['channel']),
                    'method' => self::text($row['method']),
                    'url' => self::text($row['url']),
                    'endpoint' => self::text($row['endpoint']),
                ];
            }
        }

        return null;
    }

    private function message(string $reference): ?string
    {
        $reference = trim($reference, '<> ');
        $id = $this->connection->fetchOne('SELECT id FROM '.$this->tables->send.' WHERE id = ? AND channel IN (?)', [$reference, self::MESSAGE_CHANNELS], [1 => ArrayParameterType::STRING]);
        if (\is_string($id)) {
            return $id;
        }

        $id = $this->connection->fetchOne('SELECT send_id FROM '.$this->tables->message.' WHERE provider_id IN (?)', [[$reference, '<'.$reference.'>']], [ArrayParameterType::STRING]);

        return \is_string($id) ? $id : null;
    }

    private function file(string $partner, string $reference): ?string
    {
        $names = array_keys(array_filter($this->files, static fn (string $key): bool => $key === $partner));
        if ([] === $names) {
            return null;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT f.send_id, f.path, f.target FROM '.$this->tables->file.' f JOIN '.$this->tables->send." s ON s.id = f.send_id WHERE s.partner IN (?) AND s.method IN ('WRITE', 'MOVE', 'COPY') AND s.category IS NULL AND (f.target LIKE ? OR f.path LIKE ?) ORDER BY s.sent_at DESC, s.id DESC",
            [$names, '%'.$reference, '%'.$reference],
            [ArrayParameterType::STRING],
        );
        foreach ($rows as $row) {
            $final = \is_string($row['target']) ? $row['target'] : self::text($row['path']);
            if (basename($final) === $reference) {
                return self::text($row['send_id']);
            }
        }

        return null;
    }

    private function call(string $partner, string $reference): ?string
    {
        $names = array_keys(array_filter($this->clients, static fn (string $key): bool => $key === $partner));
        if ([] === $names) {
            return null;
        }

        $id = $this->connection->fetchOne('SELECT id FROM '.$this->tables->send." WHERE partner IN (?) AND channel = 'http' AND request_id = ? ORDER BY sent_at DESC, id DESC", [$names, $reference], [ArrayParameterType::STRING]);

        return \is_string($id) ? $id : null;
    }

    private function summary(string $sendId): string
    {
        $statuses = array_map(self::text(...), $this->connection->fetchFirstColumn('SELECT DISTINCT status FROM '.$this->tables->outcome.' WHERE send_id = ?', [$sendId]));
        $failed = \in_array(OutcomeStatus::Failed->value, $statuses, true);
        $succeeded = \in_array(OutcomeStatus::Succeeded->value, $statuses, true);

        return match (true) {
            $failed && $succeeded => self::PARTIAL,
            $failed => OutcomeStatus::Failed->value,
            $succeeded => OutcomeStatus::Succeeded->value,
            default => OutcomeStatus::Progress->value,
        };
    }

    private static function detail(DeferredOutcome $outcome): ?string
    {
        $parts = array_filter([$outcome->item, $outcome->recipient], static fn (?string $part): bool => null !== $part && '' !== $part);
        $text = $outcome->reason ?? $outcome->code;
        if ([] === $parts) {
            return $text;
        }

        return implode(' · ', $parts).(null !== $text ? ': '.$text : '');
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
