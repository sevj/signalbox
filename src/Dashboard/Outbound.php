<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Doctrine\DBAL\Connection;
use Signalbox\Log\FileTable;
use Signalbox\Log\OutcomeTable;
use Signalbox\Log\Problems;
use Signalbox\Log\ProblemTable;
use Signalbox\Log\SendTable;
use Switchyard\Kit\Partner\PartnerDirectory;

/**
 * What Signalbox sends out that is no call: the file channels (signalbox.files), each with the files it dropped
 * and, when the partner answers (an acknowledgement Tollbooth receives and hands back as outcomes), the state of
 * that answer. The outbound counterpart of Tollbooth's inbound sources.
 *
 * @internal
 *
 * @phpstan-type Channel array{name: string, partner: string, title: string, storage: string, answer_within: string|null, drops: int, failures: int, last: \DateTimeImmutable|null, problems: int, waiting: int, late: int}
 * @phpstan-type Drop array{id: string, path: string, at: \DateTimeImmutable, failed: bool, error: string|null, answer: string, answered_at: \DateTimeImmutable|null, due: \DateTimeImmutable|null}
 */
final readonly class Outbound
{
    public const string ANSWERED = 'answered';
    public const string PARTIAL = 'partial';
    public const string REFUSED = 'refused';
    public const string WAITING = 'waiting';
    public const string LATE = 'late';
    /** The channel expects no answer: nothing to wait for. */
    public const string NONE = 'none';

    /**
     * @param array<string, array{storage: string, partner_key: string|null, answer_within?: string|null}> $files signalbox.files, by channel name
     */
    public function __construct(
        private Connection $connection,
        private array $files,
        private ?PartnerDirectory $partners = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->files);
    }

    public function has(string $name): bool
    {
        return isset($this->files[$name]);
    }

    /**
     * @return list<Channel>
     */
    public function channels(\DateTimeImmutable $now): array
    {
        return array_map(fn (string $name): array => $this->channel($name, $now), $this->names());
    }

    /**
     * @return Channel
     */
    public function channel(string $name, \DateTimeImmutable $now): array
    {
        $config = $this->files[$name];
        $partner = $config['partner_key'] ?? $name;
        $since = Problems::time($now->modify('-24 hours'));
        $counts = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS n, SUM(CASE WHEN category IS NULL THEN 0 ELSE 1 END) AS failed FROM '.SendTable::NAME." WHERE partner = ? AND channel = 'file' AND method = 'WRITE' AND sent_at >= ?",
            [$name, $since],
        ) ?: [];
        $last = $this->connection->fetchOne('SELECT MAX(sent_at) FROM '.SendTable::NAME." WHERE partner = ? AND channel = 'file' AND method = 'WRITE' AND category IS NULL", [$name]);
        $waiting = 0;
        $late = 0;
        foreach ($this->drops($name, $now, 200) as $drop) {
            $waiting += self::WAITING === $drop['answer'] ? 1 : 0;
            $late += self::LATE === $drop['answer'] ? 1 : 0;
        }

        return [
            'name' => $name,
            'partner' => $partner,
            'title' => null !== $this->partners && $this->partners->has($partner) ? $this->partners->identity($partner)->name : $partner,
            'storage' => $config['storage'],
            'answer_within' => $config['answer_within'] ?? null,
            'drops' => self::int($counts['n'] ?? 0),
            'failures' => self::int($counts['failed'] ?? 0),
            'last' => \is_string($last) ? self::time($last) : null,
            'problems' => self::int($this->connection->fetchOne('SELECT COUNT(*) FROM '.ProblemTable::NAME.' WHERE partner = ? AND open_key IS NOT NULL', [$name])),
            'waiting' => $waiting,
            'late' => $late,
        ];
    }

    /**
     * How many answers are late, across the channels: the counter of the outbound menu item.
     */
    public function late(\DateTimeImmutable $now): int
    {
        $late = 0;
        foreach ($this->names() as $name) {
            foreach ($this->drops($name, $now, 50) as $drop) {
                $late += self::LATE === $drop['answer'] ? 1 : 0;
            }
        }

        return $late;
    }

    /**
     * The files the channel dropped, latest first, with the state of their answer.
     *
     * @return list<Drop>
     */
    public function drops(string $name, \DateTimeImmutable $now, int $limit = 30): array
    {
        $within = $this->files[$name]['answer_within'] ?? null;
        // A file written under a temporary name then renamed (shipments.csv.part, then shipments.csv) is one drop:
        // the rename, under the final name, is what the partner sees and what its answer refers to.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.id, s.method, s.sent_at, s.category, s.error_message, s.outcome, s.outcome_at, f.path, f.target FROM '.SendTable::NAME.' s LEFT JOIN '.FileTable::NAME." f ON f.send_id = s.id WHERE s.partner = ? AND s.channel = 'file' AND s.method IN ('WRITE', 'MOVE') ORDER BY s.sent_at DESC LIMIT ".(2 * max(1, $limit)),
            [$name],
        );
        $renamed = [];
        foreach ($rows as $row) {
            if ('MOVE' === $row['method'] && \is_string($row['path'])) {
                $renamed[$row['path']] = true;
            }
        }

        $drops = [];
        foreach ($rows as $row) {
            if ('WRITE' === $row['method'] && \is_string($row['path']) && isset($renamed[$row['path']])) {
                continue;
            }
            if (\count($drops) >= $limit) {
                break;
            }
            if (\is_string($row['target']) && '' !== $row['target']) {
                $row['path'] = $row['target'];
            }
            $at = self::time($row['sent_at']);
            $failed = null !== $row['category'];
            $due = null === $within ? null : $at->modify('+'.$within);
            $answer = match (true) {
                $failed, null === $due && null === $row['outcome'] => self::NONE,
                'succeeded' === $row['outcome'] => self::ANSWERED,
                'partial' === $row['outcome'] => self::PARTIAL,
                'failed' === $row['outcome'] => self::REFUSED,
                null !== $due && $due < $now => self::LATE,
                default => self::WAITING,
            };
            $drops[] = [
                'id' => self::text($row['id']),
                'path' => \is_string($row['path']) ? $row['path'] : '',
                'at' => $at,
                'failed' => $failed,
                'error' => \is_string($row['error_message']) ? $row['error_message'] : null,
                'answer' => $answer,
                'answered_at' => \is_string($row['outcome_at']) ? self::time($row['outcome_at']) : null,
                'due' => $due,
            ];
        }

        return $drops;
    }

    /**
     * Answers the partner sent that match no drop of this channel: kept, never lost.
     *
     * @return list<array{reference: string, item: string|null, status: string, reason: string|null, at: \DateTimeImmutable}>
     */
    public function orphans(string $name, int $limit = 20): array
    {
        $partner = $this->files[$name]['partner_key'] ?? $name;

        return array_map(static fn (array $row): array => [
            'reference' => self::text($row['reference']),
            'item' => \is_string($row['item']) ? $row['item'] : null,
            'status' => self::text($row['status']),
            'reason' => \is_string($row['reason']) ? $row['reason'] : null,
            'at' => self::time($row['received_at']),
        ], $this->connection->fetchAllAssociative(
            'SELECT reference, item, status, reason, received_at FROM '.OutcomeTable::NAME.' WHERE send_id IS NULL AND partner IN (?, ?) ORDER BY received_at DESC LIMIT '.max(1, $limit),
            [$partner, $name],
        ));
    }

    private static function time(mixed $value): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', \is_string($value) ? $value : '', new \DateTimeZone('UTC'))
            ?: new \DateTimeImmutable('@0');
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
