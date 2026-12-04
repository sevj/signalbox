<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;

/**
 * The last success and the last failure of several partners, in one query each. One member per partner, joined
 * by UNION ALL, rather than a GROUP BY: each reads the end of the (partner, sent_at) index, a GROUP BY would
 * read the whole log.
 *
 * @internal
 */
final readonly class LastSends
{
    /** SQLite joins 500 members at most. */
    private const int CHUNK = 200;

    public function __construct(
        private Connection $connection,
        private Tables $tables = new Tables(),
    ) {
    }

    /**
     * @param list<string> $partners
     *
     * @return array<string, string> when each partner last answered as expected, as stored
     */
    public function successes(array $partners): array
    {
        return array_map(static fn (array $row): string => $row['sent_at'], $this->last($partners, 'category IS NULL'));
    }

    /**
     * @param list<string> $partners
     *
     * @return array<string, array{sent_at: string, category: ?string, status: mixed, error_code: mixed}>
     */
    public function failures(array $partners): array
    {
        return $this->last($partners, 'category IS NOT NULL');
    }

    /**
     * @param list<string> $partners
     *
     * @return array<string, string> when a file was last dropped at each partner, as stored
     */
    public function drops(array $partners): array
    {
        return array_map(static fn (array $row): string => $row['sent_at'], $this->last($partners, "category IS NULL AND channel = 'file' AND method = 'WRITE'"));
    }

    /**
     * @param list<string> $partners
     *
     * @return array<string, array{sent_at: string, category: ?string, status: mixed, error_code: mixed}>
     */
    private function last(array $partners, string $condition): array
    {
        $found = [];
        foreach (array_chunk($partners, self::CHUNK) as $chunk) {
            $members = [];
            foreach (array_keys($chunk) as $i) {
                $members[] = \sprintf('SELECT * FROM (SELECT partner, sent_at, category, status, error_code FROM %s WHERE partner = ? AND %s ORDER BY sent_at DESC, id DESC LIMIT 1) last_%d', $this->tables->send, $condition, $i);
            }
            foreach ($this->connection->fetchAllAssociative(implode(' UNION ALL ', $members), $chunk) as $row) {
                if (\is_string($row['partner']) && \is_string($row['sent_at'])) {
                    $found[$row['partner']] = ['sent_at' => $row['sent_at'], 'category' => \is_string($row['category']) ? $row['category'] : null, 'status' => $row['status'], 'error_code' => $row['error_code']];
                }
            }
        }

        return $found;
    }
}
