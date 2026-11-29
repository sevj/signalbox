<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * What a message adds to its send: recipients, subject, template, attachments, the provider's id, its
 * status and timeline, and its body when kept. Blocked addresses live next to it.
 *
 * @internal
 */
final class MessageTable
{
    public const string NAME = 'signalbox_message';
    public const string BLOCKED = 'signalbox_blocked_address';

    public static function define(Schema $schema): void
    {
        $table = $schema->createTable(self::NAME);
        $table->addColumn('send_id', Types::STRING, ['length' => 36]);
        $table->addColumn('recipients', Types::TEXT);
        $table->addColumn('subject', Types::TEXT, ['notnull' => false]);
        $table->addColumn('template', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('size', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('attachments', Types::TEXT, ['notnull' => false]);
        $table->addColumn('provider_id', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('status', Types::STRING, ['length' => 20]);
        $table->addColumn('timeline', Types::TEXT);
        $table->addColumn('body', Types::TEXT, ['notnull' => false]);
        $table->addColumn('body_until', Types::STRING, ['length' => 23, 'notnull' => false]);
        $table->setPrimaryKey(['send_id']);
        $table->addIndex(['provider_id'], 'signalbox_message_provider');

        $blocked = $schema->createTable(self::BLOCKED);
        $blocked->addColumn('address', Types::STRING, ['length' => 255]);
        $blocked->addColumn('channel', Types::STRING, ['length' => 16]);
        $blocked->addColumn('reason', Types::STRING, ['length' => 32]);
        $blocked->addColumn('detail', Types::TEXT, ['notnull' => false]);
        $blocked->addColumn('blocked_at', Types::STRING, ['length' => 23]);
        $blocked->addColumn('blocked_by', Types::STRING, ['length' => 255, 'notnull' => false]);
        $blocked->addColumn('held', Types::INTEGER, ['default' => 0]);
        $blocked->addColumn('last_send_id', Types::STRING, ['length' => 36, 'notnull' => false]);
        $blocked->setPrimaryKey(['address']);
    }
}
