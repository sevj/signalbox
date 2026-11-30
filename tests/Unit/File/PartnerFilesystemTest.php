<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\File;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\TestCase;
use Signalbox\File\PartnerFilesystem;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Files;
use Signalbox\Log\Problems;
use Signalbox\Log\SignalboxSchema;

final class PartnerFilesystemTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
    }

    public function testADroppedFileIsLoggedWithItsSizeAndChecksum(): void
    {
        $storage = $this->partner(new InMemoryFilesystemAdapter(), keep: true);

        $storage->write('outbox/orders-20261129-0030.csv', "id;qty\n1;2\n");

        $send = $this->connection->fetchAssociative('SELECT channel, partner, method, endpoint, category FROM signalbox_send');
        self::assertSame(['channel' => 'file', 'partner' => 'carrier_sftp', 'method' => 'WRITE', 'endpoint' => '/outbox/orders-{n}-{n}.csv', 'category' => null], $send);
        $file = $this->connection->fetchAssociative('SELECT path, size, sha256 FROM signalbox_file');
        self::assertIsArray($file);
        self::assertSame('outbox/orders-20261129-0030.csv', $file['path']);
        self::assertEquals(11, $file['size']);
        self::assertSame(hash('sha256', "id;qty\n1;2\n"), $file['sha256']);
        $sendId = $this->connection->fetchOne('SELECT send_id FROM signalbox_file');
        self::assertIsString($sendId);
        self::assertSame("id;qty\n1;2\n", (new Files($this->connection))->copy($sendId));
    }

    public function testAMoveKeepsItsTarget(): void
    {
        $storage = $this->partner(new InMemoryFilesystemAdapter());
        $storage->write('outbox/a.csv.part', 'x');

        $storage->move('outbox/a.csv.part', 'outbox/a.csv');

        self::assertSame(['MOVE' => 'outbox/a.csv'], $this->connection->fetchAllKeyValue("SELECT s.method, f.target FROM signalbox_send s JOIN signalbox_file f ON f.send_id = s.id WHERE s.method = 'MOVE'"));
    }

    public function testAFailureIsLoggedThenTheOriginalExceptionIsThrownAgain(): void
    {
        $refusing = new class extends InMemoryFilesystemAdapter {
            public function write(string $path, string $contents, Config $config): void
            {
                throw UnableToWriteFile::atLocation($path, 'Permission denied', new \RuntimeException('SSH_FX_PERMISSION_DENIED'));
            }
        };

        try {
            $this->partner($refusing)->write('outbox/b.csv', 'x');
            self::fail('The storage must throw.');
        } catch (UnableToWriteFile) {
        }

        $send = $this->connection->fetchAssociative('SELECT category, error_code, error_message, problem_id FROM signalbox_send');
        self::assertIsArray($send);
        self::assertSame('auth', $send['category']);
        self::assertSame('UnableToWriteFile', $send['error_code']);
        self::assertIsString($send['error_message']);
        self::assertStringContainsString('SSH_FX_PERMISSION_DENIED', $send['error_message']);
        self::assertNotNull($send['problem_id']);
    }

    private function partner(InMemoryFilesystemAdapter $adapter, bool $keep = false): PartnerFilesystem
    {
        $problems = new Problems($this->connection);

        return new PartnerFilesystem(new Filesystem($adapter), 'carrier_sftp', new DbalSendLog($this->connection, $problems), new Files($this->connection), keep: $keep);
    }
}
