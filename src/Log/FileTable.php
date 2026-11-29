<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * What a file operation adds to its send: the path, the target of a move or copy, size, checksum, and a
 * copy of the content while it is kept.
 *
 * @internal
 */
final class FileTable
{
    public const string NAME = 'signalbox_file';

    public static function define(Schema $schema): void
    {
        $table = $schema->createTable(self::NAME);
        $table->addColumn('send_id', Types::STRING, ['length' => 36]);
        $table->addColumn('path', Types::TEXT);
        $table->addColumn('target', Types::TEXT, ['notnull' => false]);
        $table->addColumn('size', Types::BIGINT, ['notnull' => false]);
        $table->addColumn('sha256', Types::STRING, ['length' => 64, 'notnull' => false]);
        $table->addColumn('copy', Types::TEXT, ['notnull' => false]);
        $table->addColumn('copy_until', Types::STRING, ['length' => 23, 'notnull' => false]);
        $table->setPrimaryKey(['send_id']);
    }
}
