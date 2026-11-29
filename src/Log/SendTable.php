<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * The send log's table: one row per send, whatever its channel (http now; mail, sms, chat and file in
 * V2), the channel's own details going to side tables.
 *
 * @internal
 */
final class SendTable
{
    public const string NAME = 'signalbox_send';

    public static function define(Schema $schema): void
    {
        $table = $schema->createTable(self::NAME);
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
        $table->addColumn('tags', Types::TEXT, ['notnull' => false]);
        $table->addColumn('body_excerpt', Types::TEXT, ['notnull' => false]);
        $table->addColumn('sent_at', Types::STRING, ['length' => 23]);
        $table->addColumn('problem_id', Types::STRING, ['length' => 36, 'notnull' => false]);
        $table->addColumn('outcome', Types::STRING, ['length' => 16, 'notnull' => false]);
        $table->addColumn('outcome_at', Types::STRING, ['length' => 23, 'notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['partner', 'sent_at'], 'signalbox_send_partner');
        $table->addIndex(['category', 'sent_at'], 'signalbox_send_category');
        $table->addIndex(['sent_at'], 'signalbox_send_sent_at');
        $table->addIndex(['problem_id', 'sent_at'], 'signalbox_send_problem');
        $table->addIndex(['cause'], 'signalbox_send_cause');
        $table->addIndex(['request_id'], 'signalbox_send_request');
    }
}
