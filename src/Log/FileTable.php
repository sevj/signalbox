<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;

/**
 * What a file operation adds to its send: the path, the target of a move or copy, size, checksum, and a
 * copy of the content while it is kept. It goes with its send when the retention deletes it.
 *
 * @internal
 */
final class FileTable
{
    /** The table's name with the default prefix. */
    public const string NAME = 'signalbox_file';

    public static function define(Schema $schema, Tables $tables = new Tables()): void
    {
        $table = $schema->createTable($tables->file);
        $table->addColumn('send_id', Types::STRING, ['length' => 36]);
        $table->addColumn('path', Types::TEXT);
        $table->addColumn('target', Types::TEXT, ['notnull' => false]);
        $table->addColumn('size', Types::BIGINT, ['notnull' => false]);
        $table->addColumn('sha256', Types::STRING, ['length' => 64, 'notnull' => false]);
        $table->addColumn('copy', Types::TEXT, ['notnull' => false]);
        $table->addColumn('copy_until', UtcDateTimeImmutableType::NAME, ['notnull' => false]);
        $table->setPrimaryKey(['send_id']);
        $table->addForeignKeyConstraint($tables->send, ['send_id'], ['id'], ['onDelete' => 'CASCADE'], $tables->prefix.'file_send_fk');
    }
}
