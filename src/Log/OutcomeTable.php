<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * The answers partners give later about a send (switchyard-contracts' DeferredOutcome): a mail
 * delivered or bounced, an acknowledgement line for a dropped file. One row per outcome, keyed by the
 * outcome's own dedupe key, so a replayed reception adds nothing.
 *
 * @internal
 */
final class OutcomeTable
{
    public const string NAME = 'signalbox_outcome';

    public static function define(Schema $schema): void
    {
        $table = $schema->createTable(self::NAME);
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
        $table->addColumn('occurred_at', Types::STRING, ['length' => 23]);
        $table->addColumn('received_at', Types::STRING, ['length' => 23]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['send_id', 'occurred_at'], 'signalbox_outcome_send');
        $table->addIndex(['partner', 'received_at'], 'signalbox_outcome_partner');
    }
}
