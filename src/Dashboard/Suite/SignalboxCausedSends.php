<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Correlation\CausedObjectsBatchInterface;

/**
 * The sends another product's object caused (a Fluxx step, a Headway execution, a Tollbooth call), for that
 * object's page: every channel, from the cause recorded with each send. The cause is matched as it was written,
 * never interpreted: each product asks for its own objects.
 *
 * @internal
 */
final readonly class SignalboxCausedSends implements CausedObjectsProviderInterface, CausedObjectsBatchInterface
{
    /** SQLite takes 500 selects in a union at most. */
    private const int UNION = 100;

    public function __construct(private Connection $connection, private Tables $tables = new Tables())
    {
    }

    public function causedBy(ObjectReference $cause, int $limit = 20): array
    {
        return $this->causedByEach([$cause], $limit)[(string) $cause] ?? [];
    }

    public function causedByEach(array $causes, int $limit = 20): array
    {
        // A cause is recorded cut to the column's 255 characters: a longer one never matched what was written.
        $causes = array_values(array_filter(array_unique(array_map(strval(...), $causes)), static fn (string $cause): bool => mb_strlen($cause) <= 255));
        if ($limit < 1) {
            return [];
        }

        $started = [];
        // One limited read per cause in a union: each stops after $limit rows of the index on the cause.
        foreach (array_chunk($causes, self::UNION) as $chunk) {
            $selects = [];
            $parameters = [];
            foreach ($chunk as $i => $cause) {
                $selects[] = \sprintf('SELECT * FROM (SELECT id, cause, sent_at FROM %s WHERE cause = ? ORDER BY sent_at DESC, id DESC LIMIT %d) cause_%d', $this->tables->send, $limit, $i);
                $parameters[] = $cause;
            }
            foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT id, cause FROM (%s) started ORDER BY sent_at DESC, id DESC', implode(' UNION ALL ', $selects)), $parameters) as $row) {
                $started[self::text($row['cause'])][] = new ObjectReference(SignalboxLinks::PRODUCT, 'send', self::text($row['id']));
            }
        }

        return $started;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
