<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema as DbalSchema;

/**
 * Creates or updates Signalbox's tables.
 *
 * @internal
 */
final readonly class Schema
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<string>
     */
    public function setupSql(): array
    {
        $schema = new DbalSchema();
        SendTable::define($schema);
        ProblemTable::define($schema);
        MessageTable::define($schema);
        FileTable::define($schema);
        OutcomeTable::define($schema);

        $manager = $this->connection->createSchemaManager();
        $platform = $this->connection->getDatabasePlatform();
        $comparator = $manager->createComparator();
        $sql = [];
        foreach ($schema->getTables() as $table) {
            if (!$manager->tablesExist([$table->getName()])) {
                $sql = [...$sql, ...$platform->getCreateTableSQL($table)];
                continue;
            }

            $diff = $comparator->compareTables($manager->introspectTable($table->getName()), $table);
            if (!$diff->isEmpty()) {
                $sql = [...$sql, ...$platform->getAlterTableSQL($diff)];
            }
        }

        return $sql;
    }

    /**
     * @return list<string>
     */
    public function setup(): array
    {
        $sql = $this->setupSql();
        foreach ($sql as $statement) {
            $this->connection->executeStatement($statement);
        }

        return $sql;
    }
}
