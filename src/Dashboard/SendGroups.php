<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;

/**
 * The sends page grouped: by what caused the sends (a Fluxx run, an API call, a scheduled job), unfolded by
 * request, or by request, unfolded by what caused them. A row tells how many sends, to whom and how they ended,
 * never the cause's own story: that belongs to its product.
 *
 * @internal
 */
final readonly class SendGroups
{
    public const string BY_CAUSE = 'cause';
    public const string BY_ENDPOINT = 'endpoint';

    /** The sends of one group read at most for its p95, newest first: a week of a busy run stays cheap. */
    public function __construct(
        private Board $board,
        private Connection $connection,
    ) {
    }

    /**
     * @param array<string, string|null> $filters
     *
     * @return list<SendGroup> the groups of the page, the latest send first, one more than $limit when a next page
     *                         exists
     */
    public function groups(array $filters, string $by, int $limit, int $offset): array
    {
        $outer = self::BY_ENDPOINT === $by ? ['s.partner', 's.method', 's.endpoint'] : ['COALESCE(s.work, s.cause)'];
        $keys = $this->board->filteredSends($filters)
            ->select(...array_map(static fn (string $column, int $i): string => $column.' AS k'.$i, $outer, array_keys($outer)))
            ->addSelect('MAX(s.sent_at) AS last')
            ->groupBy(...$outer)
            ->orderBy('MAX(s.sent_at)', 'DESC')
            ->setMaxResults($limit + 1)
            ->setFirstResult(max(0, $offset))
            ->executeQuery()->fetchAllAssociative();
        if ([] === $keys) {
            return [];
        }

        $rows = $this->restrict($this->board->filteredSends($filters), $by, $keys)
            ->select('s.work', 's.cause', 's.partner', 's.method', 's.endpoint', 's.status', 's.category', 's.error_code', 'COUNT(*) AS n', 'MIN(s.sent_at) AS first', 'MAX(s.sent_at) AS last')
            ->groupBy('s.work', 's.cause', 's.partner', 's.method', 's.endpoint', 's.status', 's.category', 's.error_code')
            ->executeQuery()->fetchAllAssociative();

        // The 95th percentile of each group and each line, the ceil(0.95 n)th duration once sorted: picked by the
        // database, which returns one row per group and line instead of every send of the period.
        $work = "COALESCE(NULLIF(s.work, ''), s.cause)";
        $line = $work.', s.cause, s.partner, s.method, s.endpoint';
        $group = self::BY_ENDPOINT === $by ? 's.partner, s.method, s.endpoint' : $work;
        $ranked = $this->restrict($this->board->filteredSends($filters), $by, $keys)
            ->select('s.work', 's.cause', 's.partner', 's.method', 's.endpoint', 'COALESCE(s.duration_ms, 0) AS duration_ms')
            ->addSelect('ROW_NUMBER() OVER (PARTITION BY '.$line.' ORDER BY COALESCE(s.duration_ms, 0)) AS line_rank', 'COUNT(*) OVER (PARTITION BY '.$line.') AS line_count')
            ->addSelect('ROW_NUMBER() OVER (PARTITION BY '.$group.' ORDER BY COALESCE(s.duration_ms, 0)) AS group_rank', 'COUNT(*) OVER (PARTITION BY '.$group.') AS group_count')
            ->andWhere('(s.error_code IS NULL OR s.error_code <> :held)')->setParameter('held', Send::HELD);
        $at95 = static fn (string $rank, string $count): string => \sprintf('(%1$s * 100 >= %2$s * 95 AND (%1$s - 1) * 100 < %2$s * 95)', $rank, $count);
        $durations = $this->connection->fetchAllAssociative(
            'SELECT * FROM ('.$ranked->getSQL().') ranked WHERE '.$at95('line_rank', 'line_count').' OR '.$at95('group_rank', 'group_count'),
            $ranked->getParameters(),
            $ranked->getParameterTypes(),
        );

        $errors = $this->restrict($this->board->filteredSends($filters), $by, $keys)
            ->select('s.work', 's.cause', 's.partner', 's.method', 's.endpoint', 's.error_message')
            ->andWhere('s.category IS NOT NULL')->andWhere('(s.error_code IS NULL OR s.error_code <> :held)')->setParameter('held', Send::HELD)
            ->andWhere('s.error_message IS NOT NULL')
            ->orderBy('s.sent_at', 'DESC')
            ->setMaxResults(200)
            ->executeQuery()->fetchAllAssociative();

        return $this->assemble($by, $keys, $rows, $durations, $errors);
    }

    /**
     * @param list<array<string, mixed>> $keys
     */
    private function restrict(QueryBuilder $query, string $by, array $keys): QueryBuilder
    {
        if (self::BY_ENDPOINT === $by) {
            return $query->andWhere('s.endpoint IN (:endpoints)')
                ->setParameter('endpoints', array_values(array_unique(array_map(static fn (array $key): string => self::text($key['k2']), $keys))), ArrayParameterType::STRING);
        }

        $works = array_values(array_filter(array_map(static fn (array $key): ?string => \is_string($key['k0']) ? $key['k0'] : null, $keys)));
        $none = \count($works) < \count($keys);
        $conditions = [];
        if ([] !== $works) {
            $conditions[] = 'COALESCE(s.work, s.cause) IN (:works)';
            $query->setParameter('works', $works, ArrayParameterType::STRING);
        }
        if ($none) {
            $conditions[] = '(s.work IS NULL AND s.cause IS NULL)';
        }

        return $query->andWhere('('.implode(' OR ', $conditions).')');
    }

    /**
     * @param list<array<string, mixed>> $keys
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $durations
     * @param list<array<string, mixed>> $errors
     *
     * @return list<SendGroup>
     */
    private function assemble(string $by, array $keys, array $rows, array $durations, array $errors): array
    {
        $byEndpoint = self::BY_ENDPOINT === $by;

        /** @var array<string, SendGroup> $groups */
        $groups = [];
        foreach ($keys as $key) {
            $group = $byEndpoint
                ? new SendGroup(self::text($key['k0']).' '.self::text($key['k1']).' '.self::text($key['k2']), self::time($key['last']), partner: self::text($key['k0']), method: self::text($key['k1']), endpoint: self::text($key['k2']))
                : new SendGroup(\is_string($key['k0']) ? $key['k0'] : '', self::time($key['last']), work: \is_string($key['k0']) && '' !== $key['k0'] ? $key['k0'] : null);
            $groups[$group->key] = $group;
        }

        $groupOf = static fn (array $row): ?SendGroup => $groups[$byEndpoint ? self::request($row) : (self::work($row) ?? '')] ?? null;
        $itemOf = static fn (array $row): string => $byEndpoint ? (self::work($row) ?? '').'|'.self::text($row['cause']) : self::text($row['cause']).'|'.self::request($row);

        foreach ($rows as $row) {
            $group = $groupOf($row);
            if (null === $group) {
                continue;
            }
            $first = self::time($row['first']);
            $item = $group->items[$itemOf($row)] ??= new SendGroupItem(self::work($row), \is_string($row['cause']) ? $row['cause'] : null, self::text($row['partner']), self::text($row['method']), self::text($row['endpoint']), $first);
            $sends = self::int($row['n']);
            $held = Send::HELD === $row['error_code'];
            $failed = !$held && null !== $row['category'];
            $answer = $held ? 'held' : (null !== $row['status'] ? (string) self::int($row['status']) : (\is_string($row['category']) ? $row['category'] : 'sent'));
            $item->count($sends, $answer, $held, $failed, $first);
            $group->count($item, $sends, $held, $failed, $first);
        }

        $at95 = static fn (array $row, string $rank, string $count): bool => self::int($row[$rank]) * 100 >= self::int($row[$count]) * 95 && (self::int($row[$rank]) - 1) * 100 < self::int($row[$count]) * 95;
        foreach ($durations as $row) {
            $group = $groupOf($row);
            $item = $group?->items[$itemOf($row)] ?? null;
            if (null !== $item && $at95($row, 'line_rank', 'line_count')) {
                $item->p95 = self::int($row['duration_ms']);
            }
            if (null !== $group && $at95($row, 'group_rank', 'group_count')) {
                $group->p95 = self::int($row['duration_ms']);
            }
        }

        foreach ($errors as $row) {
            $item = $groupOf($row)?->items[$itemOf($row)] ?? null;
            if (null !== $item && null === $item->error) {
                $item->error = mb_substr(self::text($row['error_message']), 0, 300);
            }
        }

        $result = [];
        foreach ($groups as $group) {
            if ($group->calls > 0) {
                $group->finish();
                $result[] = $group;
            }
        }

        return $result;
    }

    /**
     * @param array<mixed> $row
     */
    private static function request(array $row): string
    {
        return self::text($row['partner']).' '.self::text($row['method']).' '.self::text($row['endpoint']);
    }

    /**
     * @param array<mixed> $row
     */
    private static function work(array $row): ?string
    {
        $work = \is_string($row['work']) && '' !== $row['work'] ? $row['work'] : $row['cause'];

        return \is_string($work) && '' !== $work ? $work : null;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function time(mixed $value): \DateTimeImmutable
    {
        return Problems::parse($value) ?? new \DateTimeImmutable('@0');
    }
}
