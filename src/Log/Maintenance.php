<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;

/**
 * Resolves the problems that stopped failing and prunes the log: successful sends are kept a short
 * time, failed sends and resolved problems longer.
 *
 * @internal
 */
final readonly class Maintenance
{
    public function __construct(
        private Connection $connection,
        private Problems $problems,
        private int $resolveAfter = 1800,
        private int $successHours = 24,
        private int $failureDays = 30,
        private readonly Tables $tables = new Tables(),
    ) {
    }

    /**
     * @return array{resolved: int, pruned_sends: int, pruned_problems: int}
     */
    public function run(\DateTimeImmutable $now): array
    {
        $resolved = $this->problems->resolveQuiet($now, $this->resolveAfter);

        $successes = Problems::time($now->modify('-'.$this->successHours.' hours'));
        $failures = Problems::time($now->modify('-'.$this->failureDays.' days'));

        // A send the partner refused later is kept as long as a failure.
        $sends = (int) $this->connection->executeStatement('DELETE FROM '.$this->tables->send." WHERE category IS NULL AND (outcome IS NULL OR outcome IN ('progress', 'succeeded')) AND sent_at < ?", [$successes]);
        $sends += (int) $this->connection->executeStatement('DELETE FROM '.$this->tables->send.' WHERE sent_at < ?', [$failures]);
        $problems = (int) $this->connection->executeStatement('DELETE FROM '.$this->tables->problem.' WHERE resolved_at IS NOT NULL AND resolved_at < ?', [$failures]);

        (new Messages($this->connection, $this->problems))->prune($now);
        (new Files($this->connection))->prune($now);
        $this->connection->executeStatement('DELETE FROM '.$this->tables->outcome.' WHERE received_at < ? OR (send_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM '.$this->tables->send.' s WHERE s.id = '.$this->tables->outcome.'.send_id))', [$failures]);

        return ['resolved' => $resolved, 'pruned_sends' => $sends, 'pruned_problems' => $problems];
    }
}
