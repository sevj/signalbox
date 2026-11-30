<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;

/**
 * The problems: failed sends grouped by partner, category, method, endpoint template, status and
 * partner code. `open_key` holds the signature while the problem is open and NULL once resolved, so
 * one open problem per signature is enforced by a unique index on every database.
 *
 * `last_send_id` has no foreign key: an open problem outlives its oldest sends' retention.
 *
 * @internal
 */
final class ProblemTable
{
    /** The table's name with the default prefix. */
    public const string NAME = 'signalbox_problem';

    public static function define(Schema $schema, Tables $tables = new Tables()): void
    {
        $table = $schema->createTable($tables->problem);
        $table->addColumn('id', Types::STRING, ['length' => 36]);
        $table->addColumn('signature', Types::STRING, ['length' => 40]);
        $table->addColumn('open_key', Types::STRING, ['length' => 40, 'notnull' => false]);
        $table->addColumn('partner', Types::STRING, ['length' => 64]);
        $table->addColumn('channel', Types::STRING, ['length' => 16]);
        $table->addColumn('category', Types::STRING, ['length' => 32]);
        $table->addColumn('method', Types::STRING, ['length' => 10]);
        $table->addColumn('endpoint', Types::STRING, ['length' => 255]);
        $table->addColumn('status', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('error_code', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('last_message', Types::TEXT, ['notnull' => false]);
        $table->addColumn('occurrences', Types::INTEGER);
        $table->addColumn('first_seen', UtcDateTimeImmutableType::NAME);
        $table->addColumn('last_seen', UtcDateTimeImmutableType::NAME);
        $table->addColumn('last_send_id', Types::STRING, ['length' => 36]);
        $table->addColumn('resolved_at', UtcDateTimeImmutableType::NAME, ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['open_key'], $tables->prefix.'problem_open');
        $table->addIndex(['partner', 'last_seen'], $tables->prefix.'problem_partner');
        $table->addIndex(['last_seen'], $tables->prefix.'problem_last_seen');
    }
}
