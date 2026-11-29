<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * The problems: failed sends grouped by partner, category, method, endpoint template, status and
 * partner code. `open_key` holds the signature while the problem is open and NULL once resolved, so
 * one open problem per signature is enforced by a unique index on every database.
 *
 * @internal
 */
final class ProblemTable
{
    public const string NAME = 'signalbox_problem';

    public static function define(Schema $schema): void
    {
        $table = $schema->createTable(self::NAME);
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
        $table->addColumn('first_seen', Types::STRING, ['length' => 23]);
        $table->addColumn('last_seen', Types::STRING, ['length' => 23]);
        $table->addColumn('last_send_id', Types::STRING, ['length' => 36]);
        $table->addColumn('resolved_at', Types::STRING, ['length' => 23, 'notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['open_key'], 'signalbox_problem_open');
        $table->addIndex(['partner', 'last_seen'], 'signalbox_problem_partner');
        $table->addIndex(['last_seen'], 'signalbox_problem_last_seen');
    }
}
