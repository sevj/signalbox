<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Groups failed sends into problems, and resolves the problems that stopped failing.
 *
 * @internal
 */
final readonly class Problems
{
    /** UTC, to the second: the suite's date column (switchyard docs/storage.md). */
    public const string FORMAT = 'Y-m-d H:i:s';

    public function __construct(private Connection $connection, private Tables $tables = new Tables())
    {
    }

    /**
     * Adds a failed send to its open problem, opening one when there is none. Returns the problem id. A send held
     * back by a limit is Signalbox's decision, not a failure of the partner: it opens no problem.
     */
    public function record(Send $send): ?string
    {
        if (null === $send->category || $send->held()) {
            return null;
        }

        $signature = sha1(implode("\x1F", [$send->partner, $send->channel, $send->category->value, $send->method, $send->endpoint, (string) $send->status, (string) $send->errorCode]));
        $at = self::time($send->sentAt);

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $id = $this->connection->fetchOne('SELECT id FROM '.$this->tables->problem.' WHERE open_key = ?', [$signature]);
            if (\is_string($id)) {
                $this->connection->executeStatement(
                    'UPDATE '.$this->tables->problem.' SET occurrences = occurrences + 1, last_seen = ?, last_message = ?, last_send_id = ? WHERE id = ?',
                    [$at, $send->errorMessage, $send->id, $id],
                );

                return $id;
            }

            try {
                $this->connection->insert($this->tables->problem, [
                    'id' => $send->id,
                    'signature' => $signature,
                    'open_key' => $signature,
                    'partner' => $send->partner,
                    'channel' => $send->channel,
                    'category' => $send->category->value,
                    'method' => $send->method,
                    'endpoint' => mb_substr($send->endpoint, 0, 255),
                    'status' => $send->status,
                    'error_code' => null !== $send->errorCode ? mb_substr($send->errorCode, 0, 255) : null,
                    'last_message' => $send->errorMessage,
                    'occurrences' => 1,
                    'first_seen' => $at,
                    'last_seen' => $at,
                    'last_send_id' => $send->id,
                ]);

                return $send->id;
            } catch (UniqueConstraintViolationException) {
                // Another process opened it meanwhile: add to it.
            }
        }

        return null;
    }

    /**
     * Resolves the open problems with no failure for $quietFor seconds. Returns how many.
     */
    public function resolveQuiet(\DateTimeImmutable $now, int $quietFor): int
    {
        $before = self::time($now->modify('-'.$quietFor.' seconds'));

        return (int) $this->connection->executeStatement(
            'UPDATE '.$this->tables->problem.' SET open_key = NULL, resolved_at = ? WHERE open_key IS NOT NULL AND last_seen < ?',
            [self::time($now), $before],
        );
    }

    public static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }

    /**
     * A time read back from a date column: to the second, or with the milliseconds rows written before
     * 0.7 may keep on SQLite.
     */
    public static function parse(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');

        return \DateTimeImmutable::createFromFormat('!'.self::FORMAT, substr($value, 0, 19), $utc) ?: null;
    }
}
