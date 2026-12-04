<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Doctrine\DBAL\Connection;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Link\LinkCauseResolverInterface;
use Switchyard\Kit\Reference\ReferencePreload;

/**
 * Who, in the application, sends through Signalbox: the counterpart of Tollbooth's consumers. Each send keeps
 * its cause (the Fluxx step, the Headway execution that made it); the products' cause resolvers bring it back
 * to the workflow or job it belongs to, so the calls of a thousand runs count under one caller.
 *
 * @internal
 *
 * @phpstan-type Caller array{end: string|null, cause: string|null, target: string, sends: int, failures: int, held: int, last: \DateTimeImmutable}
 */
final readonly class Callers
{
    /**
     * @param iterable<LinkCauseResolverInterface> $resolvers
     */
    public function __construct(
        private Connection $connection,
        private iterable $resolvers = [],
        private readonly Tables $tables = new Tables(),
    ) {
    }

    /**
     * One row per caller and per client or channel it sent through, over the last 24 hours, most sends first.
     *
     * @return list<Caller>
     */
    public function rows(\DateTimeImmutable $now): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT cause, partner, COUNT(*) AS n, SUM(CASE WHEN category IS NULL THEN 0 ELSE 1 END) AS failed, SUM(CASE WHEN error_code = ? THEN 1 ELSE 0 END) AS held, MAX(sent_at) AS last FROM '.$this->tables->send.' WHERE sent_at >= ? GROUP BY cause, partner',
            [Send::HELD, Problems::time($now->modify('-24 hours'))],
        );

        // A cause per run: without this, a day of runs is a query per run.
        ReferencePreload::into($this->resolvers, array_map(static fn (array $row): ?string => \is_string($row['cause']) ? $row['cause'] : null, $rows));

        $ends = [];
        $callers = [];
        foreach ($rows as $row) {
            $cause = \is_string($row['cause']) && '' !== $row['cause'] ? $row['cause'] : null;
            // Signalbox's own sends (token renewals) are no caller of the application.
            if (null !== $cause && str_starts_with($cause, 'signalbox:')) {
                continue;
            }
            $end = null === $cause ? null : ($ends[$cause] ??= $this->end($cause));
            $target = \is_string($row['partner']) ? $row['partner'] : '';
            $key = ($end ?? ($cause ?? '')).'|'.$target;
            $last = self::time($row['last']);
            $caller = $callers[$key] ?? ['end' => $end, 'cause' => null === $end ? $cause : null, 'target' => $target, 'sends' => 0, 'failures' => 0, 'held' => 0, 'last' => $last];
            $caller['sends'] += self::int($row['n']);
            $caller['failures'] += self::int($row['failed']);
            $caller['held'] += self::int($row['held']);
            $caller['last'] = max($caller['last'], $last);
            $callers[$key] = $caller;
        }

        $callers = array_values($callers);
        usort($callers, static fn (array $a, array $b): int => [$b['sends'], $a['target']] <=> [$a['sends'], $b['target']]);

        return $callers;
    }

    /**
     * The declared end a cause belongs to ("fluxx:workflow:wholesale_stock_sync"), or null when no product
     * claims it: the page then shows the cause itself.
     */
    private function end(string $cause): ?string
    {
        try {
            $reference = ObjectReference::fromString($cause);
        } catch (\InvalidArgumentException) {
            return null;
        }
        foreach ($this->resolvers as $resolver) {
            $end = $resolver->origin($reference);
            if ($end instanceof LinkEnd) {
                return (string) $end;
            }
        }

        return null;
    }

    private static function time(mixed $value): \DateTimeImmutable
    {
        return Problems::parse($value) ?? new \DateTimeImmutable('@0');
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
