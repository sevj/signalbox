<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;

/**
 * The files' side of the log: path, size, checksum and, while kept, a copy of the content.
 *
 * @internal
 */
final readonly class Files
{
    /** Larger contents are not copied, whatever the configuration. */
    public const int MAX_COPY = 2097152;

    public function __construct(private Connection $connection, private readonly Tables $tables = new Tables())
    {
    }

    public function record(string $sendId, string $path, ?string $target, ?int $size, ?string $sha256, ?string $copy, ?\DateTimeImmutable $copyUntil): void
    {
        $kept = null !== $copy && \strlen($copy) <= self::MAX_COPY ? $copy : null;
        $this->connection->insert($this->tables->file, [
            'send_id' => $sendId,
            'path' => $path,
            'target' => $target,
            'size' => $size,
            'sha256' => $sha256,
            'copy' => null !== $kept ? base64_encode($kept) : null,
            'copy_until' => null !== $kept && null !== $copyUntil ? Problems::time($copyUntil) : null,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $sendId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT send_id, path, target, size, sha256, copy IS NOT NULL AS kept, copy_until FROM '.$this->tables->file.' WHERE send_id = ?', [$sendId]);

        return false === $row ? null : $row;
    }

    public function copy(string $sendId): ?string
    {
        $copy = $this->connection->fetchOne('SELECT copy FROM '.$this->tables->file.' WHERE send_id = ?', [$sendId]);
        $decoded = \is_string($copy) ? base64_decode($copy, true) : false;

        return false === $decoded ? null : $decoded;
    }

    public function prune(\DateTimeImmutable $now): int
    {
        $count = (int) $this->connection->executeStatement('UPDATE '.$this->tables->file.' SET copy = NULL, copy_until = NULL WHERE copy_until IS NOT NULL AND copy_until < ?', [Problems::time($now)]);

        return $count + (int) $this->connection->executeStatement('DELETE FROM '.$this->tables->file.' WHERE send_id NOT IN (SELECT id FROM '.$this->tables->send.')');
    }
}
