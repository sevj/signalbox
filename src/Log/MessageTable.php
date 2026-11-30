<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;

/**
 * What a message adds to its send: recipients, subject, template, attachments, the provider's id, its
 * status and timeline, and its body when kept. Blocked addresses live next to it.
 *
 * A message goes with its send when the retention deletes it. A blocked address keeps `last_send_id`
 * without a foreign key: it stays blocked after that send is purged.
 *
 * @internal
 */
final class MessageTable
{
    /** The tables' names with the default prefix. */
    public const string NAME = 'signalbox_message';
    public const string BLOCKED = 'signalbox_blocked_address';

    public static function define(Schema $schema, Tables $tables = new Tables()): void
    {
        $table = $schema->createTable($tables->message);
        $table->addColumn('send_id', Types::STRING, ['length' => 36]);
        $table->addColumn('recipients', Types::JSON);
        $table->addColumn('subject', Types::TEXT, ['notnull' => false]);
        $table->addColumn('template', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('size', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('attachments', Types::JSON, ['notnull' => false]);
        $table->addColumn('provider_id', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('status', Types::STRING, ['length' => 20]);
        $table->addColumn('timeline', Types::JSON);
        $table->addColumn('body', Types::TEXT, ['notnull' => false]);
        $table->addColumn('body_until', UtcDateTimeImmutableType::NAME, ['notnull' => false]);
        $table->setPrimaryKey(['send_id']);
        $table->addIndex(['provider_id'], $tables->prefix.'message_provider');
        $table->addForeignKeyConstraint($tables->send, ['send_id'], ['id'], ['onDelete' => 'CASCADE'], $tables->prefix.'message_send_fk');

        $blocked = $schema->createTable($tables->blocked);
        $blocked->addColumn('address', Types::STRING, ['length' => 255]);
        $blocked->addColumn('channel', Types::STRING, ['length' => 16]);
        $blocked->addColumn('reason', Types::STRING, ['length' => 32]);
        $blocked->addColumn('detail', Types::TEXT, ['notnull' => false]);
        $blocked->addColumn('blocked_at', UtcDateTimeImmutableType::NAME);
        $blocked->addColumn('blocked_by', Types::STRING, ['length' => 255, 'notnull' => false]);
        $blocked->addColumn('held', Types::INTEGER, ['default' => 0]);
        $blocked->addColumn('last_send_id', Types::STRING, ['length' => 36, 'notnull' => false]);
        $blocked->setPrimaryKey(['address']);
    }
}
