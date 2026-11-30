<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;

/**
 * The answers partners give later about a send (switchyard-contracts' DeferredOutcome): a mail
 * delivered or bounced, an acknowledgement line for a dropped file. One row per outcome, keyed by the
 * outcome's own dedupe key, so a replayed reception adds nothing.
 *
 * An outcome matched to a send goes with it when the retention deletes the send; one that matched no
 * send (`send_id` NULL) stays until its own retention.
 *
 * @internal
 */
final class OutcomeTable
{
    /** The table's name with the default prefix. */
    public const string NAME = 'signalbox_outcome';

    public static function define(Schema $schema, Tables $tables = new Tables()): void
    {
        $table = $schema->createTable($tables->outcome);
        $table->addColumn('id', Types::STRING, ['length' => 64]);
        $table->addColumn('send_id', Types::STRING, ['length' => 36, 'notnull' => false]);
        $table->addColumn('partner', Types::STRING, ['length' => 64]);
        $table->addColumn('kind', Types::STRING, ['length' => 16, 'notnull' => false]);
        $table->addColumn('reference', Types::STRING, ['length' => 255]);
        $table->addColumn('item', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('recipient', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('status', Types::STRING, ['length' => 16]);
        $table->addColumn('permanent', Types::BOOLEAN, ['default' => false]);
        $table->addColumn('reason', Types::TEXT, ['notnull' => false]);
        $table->addColumn('code', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('evidence', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('occurred_at', UtcDateTimeImmutableType::NAME);
        $table->addColumn('received_at', UtcDateTimeImmutableType::NAME);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['send_id', 'occurred_at'], $tables->prefix.'outcome_send');
        $table->addIndex(['partner', 'received_at'], $tables->prefix.'outcome_partner');
        $table->addForeignKeyConstraint($tables->send, ['send_id'], ['id'], ['onDelete' => 'CASCADE'], $tables->prefix.'outcome_send_fk');
    }
}
