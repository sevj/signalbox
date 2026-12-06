<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;

/**
 * The send log's table: one row per send, whatever its channel (http, mail, sms, chat, file), the
 * channel's own details going to side tables.
 *
 * Times are to the second (the suite's date column): sends within the same second are ordered by their
 * id, a UUID v7 that grows with time.
 *
 * @internal
 */
final class SendTable
{
    /** The table's name with the default prefix. */
    public const string NAME = 'signalbox_send';

    public static function define(Schema $schema, Tables $tables = new Tables()): void
    {
        $table = $schema->createTable($tables->send);
        $table->addColumn('id', Types::STRING, ['length' => 36]);
        $table->addColumn('channel', Types::STRING, ['length' => 16]);
        $table->addColumn('partner', Types::STRING, ['length' => 64]);
        $table->addColumn('method', Types::STRING, ['length' => 10]);
        $table->addColumn('url', Types::TEXT);
        $table->addColumn('endpoint', Types::STRING, ['length' => 255]);
        $table->addColumn('status', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('category', Types::STRING, ['length' => 32, 'notnull' => false]);
        $table->addColumn('error_code', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('error_message', Types::TEXT, ['notnull' => false]);
        $table->addColumn('duration_ms', Types::INTEGER);
        $table->addColumn('attempts', Types::SMALLINT);
        $table->addColumn('request_id', Types::STRING, ['length' => 64, 'notnull' => false]);
        $table->addColumn('cause', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('work', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('origin', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('tags', Types::JSON, ['notnull' => false]);
        $table->addColumn('body_excerpt', Types::TEXT, ['notnull' => false]);
        $table->addColumn('sent_at', UtcDateTimeImmutableType::NAME);
        $table->addColumn('problem_id', Types::STRING, ['length' => 36, 'notnull' => false]);
        $table->addColumn('outcome', Types::STRING, ['length' => 16, 'notnull' => false]);
        $table->addColumn('outcome_at', UtcDateTimeImmutableType::NAME, ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['partner', 'sent_at'], $tables->prefix.'send_partner');
        $table->addIndex(['category', 'sent_at'], $tables->prefix.'send_category');
        $table->addIndex(['sent_at'], $tables->prefix.'send_sent_at');
        $table->addIndex(['problem_id', 'sent_at'], $tables->prefix.'send_problem');
        $table->addIndex(['cause'], $tables->prefix.'send_cause');
        $table->addIndex(['work', 'sent_at'], $tables->prefix.'send_work');
        $table->addIndex(['request_id'], $tables->prefix.'send_request');
        // A problem resolved long ago is purged; the sends it grouped, if any are left, lose the link.
        $table->addForeignKeyConstraint($tables->problem, ['problem_id'], ['id'], ['onDelete' => 'SET NULL'], $tables->prefix.'send_problem_fk');
    }
}
