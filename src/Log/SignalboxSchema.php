<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Switchyard\Kit\Schema\DbalSchemaProvider;
use Switchyard\Kit\Schema\UpgradeStep;

/**
 * Signalbox's tables, for `switchyard:setup` and `signalbox:setup` (switchyard docs/storage.md).
 *
 * @internal
 */
final class SignalboxSchema extends DbalSchemaProvider
{
    /** Up to 0.6 times were text (`Y-m-d H:i:s.v`) and JSON lived in text columns. */
    public const string TYPED_COLUMNS = '0.7-typed-columns';

    /** @var array<string, array<string, bool>> the date columns by table key, true when NOT NULL */
    private const array TIMES = [
        'send' => ['sent_at' => true, 'outcome_at' => false],
        'problem' => ['first_seen' => true, 'last_seen' => true, 'resolved_at' => false],
        'message' => ['body_until' => false],
        'blocked' => ['blocked_at' => true],
        'file' => ['copy_until' => false],
        'outcome' => ['occurred_at' => true, 'received_at' => true],
    ];

    /** @var array<string, array<string, bool>> the JSON columns by table key, true when NOT NULL */
    private const array JSON = [
        'send' => ['tags' => false],
        'message' => ['recipients' => true, 'attachments' => false, 'timeline' => true],
    ];

    public function __construct(Connection $connection, private readonly Tables $tables = new Tables())
    {
        parent::__construct($connection);
    }

    public function product(): string
    {
        return 'signalbox';
    }

    protected function define(Schema $schema): void
    {
        ProblemTable::define($schema, $this->tables);
        SendTable::define($schema, $this->tables);
        MessageTable::define($schema, $this->tables);
        FileTable::define($schema, $this->tables);
        OutcomeTable::define($schema, $this->tables);
    }

    protected function upgradeSteps(): array
    {
        // No table named: the comparison that follows the step still adds the foreign keys to the dump.
        return [new UpgradeStep(self::TYPED_COLUMNS, [], $this->typedColumns(...))];
    }

    /**
     * @return list<string>
     */
    private function typedColumns(Connection $connection): array
    {
        $manager = $connection->createSchemaManager();
        $platform = $connection->getDatabasePlatform();
        $name = fn (string $key): string => match ($key) {
            'send' => $this->tables->send,
            'problem' => $this->tables->problem,
            'message' => $this->tables->message,
            'blocked' => $this->tables->blocked,
            'file' => $this->tables->file,
            default => $this->tables->outcome,
        };
        $exists = static fn (string $table): bool => $manager->tablesExist([$table]);
        $send = $this->tables->send;
        $sql = [];

        // Rows a foreign key would refuse: the retention used to delete them later.
        if ($exists($send)) {
            foreach (['message' => '', 'file' => '', 'outcome' => 'send_id IS NOT NULL AND '] as $key => $only) {
                if ($exists($name($key))) {
                    $sql[] = \sprintf('DELETE FROM %s WHERE %ssend_id NOT IN (SELECT id FROM %s)', $name($key), $only, $send);
                }
            }
            if ($exists($this->tables->problem)) {
                $sql[] = \sprintf('UPDATE %s SET problem_id = NULL WHERE problem_id IS NOT NULL AND problem_id NOT IN (SELECT id FROM %s)', $send, $this->tables->problem);
            }
        }

        // To the second, like the suite's date column: the milliseconds would round up on PostgreSQL and MySQL.
        foreach (self::TIMES as $key => $columns) {
            if (!$exists($name($key))) {
                continue;
            }
            foreach ($columns as $column => $required) {
                $sql[] = \sprintf('UPDATE %s SET %s = SUBSTR(%2$s, 1, 19) WHERE LENGTH(%2$s) > 19', $name($key), $column);
                if (!$required) {
                    $sql[] = \sprintf("UPDATE %s SET %s = NULL WHERE %2\$s = ''", $name($key), $column);
                }
            }
        }
        foreach (self::JSON as $key => $columns) {
            if (!$exists($name($key))) {
                continue;
            }
            foreach ($columns as $column => $required) {
                $sql[] = $required
                    ? \sprintf("UPDATE %s SET %s = '[]' WHERE %2\$s = ''", $name($key), $column)
                    : \sprintf("UPDATE %s SET %s = NULL WHERE %2\$s = ''", $name($key), $column);
            }
        }

        // The comparison writes these without a conversion PostgreSQL accepts; MySQL and SQLite convert alone.
        if ($platform instanceof PostgreSQLPlatform) {
            foreach ([self::TIMES, self::JSON] as $kind => $tables) {
                foreach ($tables as $key => $columns) {
                    if (!$exists($name($key))) {
                        continue;
                    }
                    foreach (array_keys($columns) as $column) {
                        $sql[] = 0 === $kind
                            ? \sprintf('ALTER TABLE %s ALTER COLUMN %s DROP DEFAULT, ALTER COLUMN %2$s TYPE TIMESTAMP(0) WITHOUT TIME ZONE USING %2$s::timestamp(0) without time zone', $name($key), $column)
                            : \sprintf('ALTER TABLE %s ALTER COLUMN %s DROP DEFAULT, ALTER COLUMN %2$s TYPE JSON USING %2$s::json', $name($key), $column);
                    }
                }
            }
        } elseif ($platform instanceof AbstractMySQLPlatform) {
            foreach ([self::TIMES, self::JSON] as $kind => $tables) {
                foreach ($tables as $key => $columns) {
                    if (!$exists($name($key))) {
                        continue;
                    }
                    foreach ($columns as $column => $required) {
                        $sql[] = \sprintf('ALTER TABLE %s MODIFY %s %s %s', $name($key), $column, 0 === $kind ? 'DATETIME' : 'JSON', $required ? 'NOT NULL' : 'DEFAULT NULL');
                    }
                }
            }
        }

        return $sql;
    }
}
