<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Log;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Signalbox\Log\BlockedAddresses;
use Signalbox\Log\Problems;
use Signalbox\Log\SignalboxSchema;
use Signalbox\Log\Tables;

final class SignalboxSchemaTest extends TestCase
{
    public function testAFreshInstallHasNothingLeftAndRecordsTheConversion(): void
    {
        $connection = self::sqlite();
        $schema = new SignalboxSchema($connection);

        $schema->apply();

        self::assertSame([], $schema->pendingSql());
        self::assertSame([SignalboxSchema::TYPED_COLUMNS], $connection->fetchFirstColumn("SELECT step FROM switchyard_schema_version WHERE product = 'signalbox'"));
        self::assertSame(['signalbox_problem', 'signalbox_send', 'signalbox_message', 'signalbox_blocked_address', 'signalbox_file', 'signalbox_outcome'], $schema->tables());
    }

    public function testTheTablesFollowTheirPrefix(): void
    {
        $connection = self::sqlite();
        $tables = new Tables('ops_sb_');
        $schema = new SignalboxSchema($connection, $tables);

        $schema->apply();
        new BlockedAddresses($connection, $tables)->block('a@example.com', 'mail', 'operator', null, 'ops@example.com');

        self::assertSame([], $schema->pendingSql());
        self::assertContains('ops_sb_send', $schema->tables());
        self::assertSame(1, self::rows($connection, 'ops_sb_blocked_address'));
        self::assertFalse($connection->createSchemaManager()->tablesExist(['signalbox_send']));
    }

    public function testATimeReadsBackWithOrWithoutItsMilliseconds(): void
    {
        self::assertSame('2026-11-30T10:00:00+00:00', Problems::parse('2026-11-30 10:00:00')?->format(\DATE_ATOM));
        self::assertSame('2026-11-30T10:00:00+00:00', Problems::parse('2026-11-30 10:00:00.600')?->format(\DATE_ATOM));
        self::assertNull(Problems::parse(''));
        self::assertNull(Problems::parse(null));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function databases(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'PostgreSQL' => ['SIGNALBOX_TEST_POSTGRES_URL'];
        yield 'MySQL' => ['SIGNALBOX_TEST_MYSQL_URL'];
    }

    #[DataProvider('databases')]
    public function testAnInstallOfTheTextColumnsIsConvertedWithItsRows(string $database): void
    {
        $connection = self::connection($database);
        foreach (self::previousSchema()->toSql($connection->getDatabasePlatform()) as $statement) {
            $connection->executeStatement($statement);
        }
        $send = ['channel' => 'http', 'partner' => 'crm', 'method' => 'POST', 'url' => 'https://crm.example/orders', 'endpoint' => '/orders', 'duration_ms' => 40, 'attempts' => 1];
        $connection->insert('signalbox_problem', ['id' => 'p1', 'signature' => 'sig', 'open_key' => 'sig', 'partner' => 'crm', 'channel' => 'http', 'category' => 'server', 'method' => 'POST', 'endpoint' => '/orders', 'occurrences' => 2, 'first_seen' => '2026-11-29 10:00:00.250', 'last_seen' => '2026-11-29 10:05:00.900', 'last_send_id' => 's1']);
        $connection->insert('signalbox_send', $send + ['id' => 's1', 'problem_id' => 'p1', 'category' => 'server', 'tags' => '{"order":"42"}', 'sent_at' => '2026-11-29 10:05:00.900', 'outcome' => 'delivered', 'outcome_at' => '2026-11-29 10:06:00.000']);
        $connection->insert('signalbox_send', $send + ['id' => 's2', 'problem_id' => 'gone', 'tags' => '', 'sent_at' => '2026-11-29 10:07:00.000', 'outcome_at' => '']);
        $connection->insert('signalbox_message', ['send_id' => 's1', 'recipients' => '["a@example.com"]', 'status' => 'sent', 'timeline' => '[{"status":"sent"}]', 'attachments' => '', 'body_until' => '']);
        $connection->insert('signalbox_message', ['send_id' => 'purged', 'recipients' => '[]', 'status' => 'sent', 'timeline' => '']);
        $connection->insert('signalbox_file', ['send_id' => 's1', 'path' => 'out/orders.csv', 'copy_until' => '2026-12-06 10:05:00.900']);
        $connection->insert('signalbox_outcome', ['id' => 'o1', 'send_id' => 's1', 'partner' => 'crm', 'reference' => 's1', 'status' => 'delivered', 'occurred_at' => '2026-11-29 10:06:00.000', 'received_at' => '2026-11-29 10:06:01.000']);
        $connection->insert('signalbox_outcome', ['id' => 'o2', 'send_id' => null, 'partner' => 'crm', 'reference' => 'unknown', 'status' => 'failed', 'occurred_at' => '2026-11-29 10:06:00.000', 'received_at' => '2026-11-29 10:06:01.000']);
        $connection->insert('signalbox_outcome', ['id' => 'o3', 'send_id' => 'purged', 'partner' => 'crm', 'reference' => 'purged', 'status' => 'failed', 'occurred_at' => '2026-11-29 10:06:00.000', 'received_at' => '2026-11-29 10:06:01.000']);
        $connection->insert('signalbox_blocked_address', ['address' => 'b@example.com', 'channel' => 'mail', 'reason' => 'bounce', 'blocked_at' => '2026-11-29 10:06:01.000', 'held' => 1]);

        $schema = new SignalboxSchema($connection);
        $schema->apply();

        self::assertSame([], $schema->pendingSql(), 'The comparison has nothing left after the conversion.');
        self::assertSame('2026-11-29 10:05:00', Problems::parse($connection->fetchOne("SELECT sent_at FROM signalbox_send WHERE id = 's1'"))?->format(Problems::FORMAT));
        self::assertSame('2026-11-29 10:05:00', Problems::parse($connection->fetchOne("SELECT last_seen FROM signalbox_problem WHERE id = 'p1'"))?->format(Problems::FORMAT));
        self::assertNull($connection->fetchOne("SELECT outcome_at FROM signalbox_send WHERE id = 's2'"));
        self::assertNull($connection->fetchOne("SELECT problem_id FROM signalbox_send WHERE id = 's2'"), 'A link to a purged problem is dropped.');
        self::assertNull($connection->fetchOne("SELECT tags FROM signalbox_send WHERE id = 's2'"));
        $tags = $connection->fetchOne("SELECT tags FROM signalbox_send WHERE id = 's1'");
        self::assertSame(['order' => '42'], \is_string($tags) ? json_decode($tags, true) : null);
        $recipients = $connection->fetchOne("SELECT recipients FROM signalbox_message WHERE send_id = 's1'");
        self::assertSame(['a@example.com'], \is_string($recipients) ? json_decode($recipients, true) : null);
        self::assertSame(1, self::rows($connection, 'signalbox_message'), 'The message of a purged send is gone.');
        self::assertSame(1, self::rows($connection, 'signalbox_file'));
        self::assertSame(['o1', 'o2'], $connection->fetchFirstColumn('SELECT id FROM signalbox_outcome ORDER BY id'));
        self::assertSame(1, self::rows($connection, 'signalbox_blocked_address'));
        self::assertSame([SignalboxSchema::TYPED_COLUMNS], $connection->fetchFirstColumn("SELECT step FROM switchyard_schema_version WHERE product = 'signalbox'"));

        $keys = $connection->createSchemaManager()->introspectTable('signalbox_message')->getForeignKeys();
        self::assertCount(1, $keys);

        // The retention deletes a send: its message, file and outcomes go with it.
        if ('sqlite' === $database) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }
        $connection->executeStatement("DELETE FROM signalbox_send WHERE id = 's1'");
        self::assertSame(0, self::rows($connection, 'signalbox_message'));
        self::assertSame(0, self::rows($connection, 'signalbox_file'));
        self::assertSame(['o2'], $connection->fetchFirstColumn('SELECT id FROM signalbox_outcome'));
    }

    private static function connection(string $database): Connection
    {
        if ('sqlite' === $database) {
            return self::sqlite();
        }
        $url = getenv($database);
        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('Set '.$database.' to run the conversion there.');
        }
        $connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql'])->parse($url));
        $manager = $connection->createSchemaManager();
        foreach (['signalbox_outcome', 'signalbox_file', 'signalbox_message', 'signalbox_blocked_address', 'signalbox_send', 'signalbox_problem', 'switchyard_schema_version'] as $table) {
            if ($manager->tablesExist([$table])) {
                $connection->executeStatement('DROP TABLE '.$table);
            }
        }

        return $connection;
    }

    private static function sqlite(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private static function rows(Connection $connection, string $table): int
    {
        $count = $connection->fetchOne('SELECT COUNT(*) FROM '.$table);

        return is_numeric($count) ? (int) $count : -1;
    }

    /**
     * The tables as 0.6 created them: times as text with milliseconds, JSON in text, no foreign key.
     */
    private static function previousSchema(): Schema
    {
        $schema = new Schema();
        $time = ['length' => 23];
        $maybe = ['notnull' => false];

        $send = $schema->createTable('signalbox_send');
        foreach (['id' => 36, 'channel' => 16, 'partner' => 64, 'method' => 10, 'endpoint' => 255] as $column => $length) {
            $send->addColumn($column, Types::STRING, ['length' => $length]);
        }
        $send->addColumn('url', Types::TEXT);
        $send->addColumn('status', Types::SMALLINT, $maybe);
        $send->addColumn('category', Types::STRING, ['length' => 32] + $maybe);
        $send->addColumn('error_code', Types::STRING, ['length' => 255] + $maybe);
        $send->addColumn('error_message', Types::TEXT, $maybe);
        $send->addColumn('duration_ms', Types::INTEGER);
        $send->addColumn('attempts', Types::SMALLINT);
        $send->addColumn('request_id', Types::STRING, ['length' => 64] + $maybe);
        $send->addColumn('cause', Types::STRING, ['length' => 255] + $maybe);
        $send->addColumn('tags', Types::TEXT, $maybe);
        $send->addColumn('body_excerpt', Types::TEXT, $maybe);
        $send->addColumn('sent_at', Types::STRING, $time);
        $send->addColumn('problem_id', Types::STRING, ['length' => 36] + $maybe);
        $send->addColumn('outcome', Types::STRING, ['length' => 16] + $maybe);
        $send->addColumn('outcome_at', Types::STRING, $time + $maybe);
        $send->setPrimaryKey(['id']);
        $send->addIndex(['partner', 'sent_at'], 'signalbox_send_partner');
        $send->addIndex(['category', 'sent_at'], 'signalbox_send_category');
        $send->addIndex(['sent_at'], 'signalbox_send_sent_at');
        $send->addIndex(['problem_id', 'sent_at'], 'signalbox_send_problem');
        $send->addIndex(['cause'], 'signalbox_send_cause');
        $send->addIndex(['request_id'], 'signalbox_send_request');

        $problem = $schema->createTable('signalbox_problem');
        foreach (['id' => 36, 'signature' => 40, 'partner' => 64, 'channel' => 16, 'category' => 32, 'method' => 10, 'endpoint' => 255, 'last_send_id' => 36] as $column => $length) {
            $problem->addColumn($column, Types::STRING, ['length' => $length]);
        }
        $problem->addColumn('open_key', Types::STRING, ['length' => 40] + $maybe);
        $problem->addColumn('status', Types::SMALLINT, $maybe);
        $problem->addColumn('error_code', Types::STRING, ['length' => 255] + $maybe);
        $problem->addColumn('last_message', Types::TEXT, $maybe);
        $problem->addColumn('occurrences', Types::INTEGER);
        $problem->addColumn('first_seen', Types::STRING, $time);
        $problem->addColumn('last_seen', Types::STRING, $time);
        $problem->addColumn('resolved_at', Types::STRING, $time + $maybe);
        $problem->setPrimaryKey(['id']);
        $problem->addUniqueIndex(['open_key'], 'signalbox_problem_open');
        $problem->addIndex(['partner', 'last_seen'], 'signalbox_problem_partner');
        $problem->addIndex(['last_seen'], 'signalbox_problem_last_seen');

        $message = $schema->createTable('signalbox_message');
        $message->addColumn('send_id', Types::STRING, ['length' => 36]);
        $message->addColumn('recipients', Types::TEXT);
        $message->addColumn('subject', Types::TEXT, $maybe);
        $message->addColumn('template', Types::STRING, ['length' => 255] + $maybe);
        $message->addColumn('size', Types::INTEGER, $maybe);
        $message->addColumn('attachments', Types::TEXT, $maybe);
        $message->addColumn('provider_id', Types::STRING, ['length' => 255] + $maybe);
        $message->addColumn('status', Types::STRING, ['length' => 20]);
        $message->addColumn('timeline', Types::TEXT);
        $message->addColumn('body', Types::TEXT, $maybe);
        $message->addColumn('body_until', Types::STRING, $time + $maybe);
        $message->setPrimaryKey(['send_id']);
        $message->addIndex(['provider_id'], 'signalbox_message_provider');

        $blocked = $schema->createTable('signalbox_blocked_address');
        $blocked->addColumn('address', Types::STRING, ['length' => 255]);
        $blocked->addColumn('channel', Types::STRING, ['length' => 16]);
        $blocked->addColumn('reason', Types::STRING, ['length' => 32]);
        $blocked->addColumn('detail', Types::TEXT, $maybe);
        $blocked->addColumn('blocked_at', Types::STRING, $time);
        $blocked->addColumn('blocked_by', Types::STRING, ['length' => 255] + $maybe);
        $blocked->addColumn('held', Types::INTEGER, ['default' => 0]);
        $blocked->addColumn('last_send_id', Types::STRING, ['length' => 36] + $maybe);
        $blocked->setPrimaryKey(['address']);

        $file = $schema->createTable('signalbox_file');
        $file->addColumn('send_id', Types::STRING, ['length' => 36]);
        $file->addColumn('path', Types::TEXT);
        $file->addColumn('target', Types::TEXT, $maybe);
        $file->addColumn('size', Types::BIGINT, $maybe);
        $file->addColumn('sha256', Types::STRING, ['length' => 64] + $maybe);
        $file->addColumn('copy', Types::TEXT, $maybe);
        $file->addColumn('copy_until', Types::STRING, $time + $maybe);
        $file->setPrimaryKey(['send_id']);

        $outcome = $schema->createTable('signalbox_outcome');
        foreach (['id' => 64, 'partner' => 64, 'reference' => 255, 'status' => 16] as $column => $length) {
            $outcome->addColumn($column, Types::STRING, ['length' => $length]);
        }
        foreach (['send_id' => 36, 'kind' => 16, 'item' => 255, 'recipient' => 255, 'code' => 255, 'evidence' => 255] as $column => $length) {
            $outcome->addColumn($column, Types::STRING, ['length' => $length] + $maybe);
        }
        $outcome->addColumn('permanent', Types::BOOLEAN, ['default' => false]);
        $outcome->addColumn('reason', Types::TEXT, $maybe);
        $outcome->addColumn('occurred_at', Types::STRING, $time);
        $outcome->addColumn('received_at', Types::STRING, $time);
        $outcome->setPrimaryKey(['id']);
        $outcome->addIndex(['send_id', 'occurred_at'], 'signalbox_outcome_send');
        $outcome->addIndex(['partner', 'received_at'], 'signalbox_outcome_partner');

        return $schema;
    }
}
