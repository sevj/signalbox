<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * The sends another product's object caused (a Fluxx step, a Headway execution, a Tollbooth call), for that
 * object's page: every channel, from the cause recorded with each send. The cause is matched as it was written,
 * never interpreted: each product asks for its own objects.
 *
 * @internal
 */
final readonly class SignalboxCausedSends implements CausedObjectsProviderInterface
{
    public function __construct(private Connection $connection, private Tables $tables = new Tables())
    {
    }

    public function causedBy(ObjectReference $cause, int $limit = 20): array
    {
        // A cause is recorded cut to the column's 255 characters: a longer one never matched what was written.
        $cause = (string) $cause;
        if ($limit < 1 || mb_strlen($cause) > 255) {
            return [];
        }

        $ids = $this->connection->fetchFirstColumn(
            \sprintf('SELECT id FROM %s WHERE cause = ? ORDER BY sent_at DESC, id DESC LIMIT ?', $this->tables->send),
            [$cause, $limit],
            [ParameterType::STRING, ParameterType::INTEGER],
        );

        return array_map(static fn (mixed $id): ObjectReference => new ObjectReference(SignalboxLinks::PRODUCT, 'send', \is_scalar($id) ? (string) $id : ''), $ids);
    }
}
