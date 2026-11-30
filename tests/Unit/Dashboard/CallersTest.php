<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Callers;
use Signalbox\Error\Category;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Link\LinkCauseResolverInterface;

final class CallersTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testTheRunsOfAWorkflowCountAsOneCallerAndTokenRenewalsAsNone(): void
    {
        $this->send('loopline', 'fluxx:step:run1/push');
        $this->send('loopline', 'fluxx:step:run2/push', Category::Rejected);
        $this->send('loopline', 'fluxx:step:run2/push', Category::Quota, Send::HELD);
        $this->send('loopline', 'signalbox:token:loopline');
        $this->send('parcelway', null);
        $this->log->flush();

        $resolver = new class implements LinkCauseResolverInterface {
            public function origin(ObjectReference $cause): ?LinkEnd
            {
                return 'fluxx' === $cause->product ? LinkEnd::object(new ObjectReference('fluxx', 'workflow', 'customer_sync')) : null;
            }
        };
        $rows = (new Callers($this->connection, [$resolver]))->rows(new \DateTimeImmutable());

        self::assertCount(2, $rows, 'one workflow through loopline, and the sends with no cause through parcelway; no token renewal');
        self::assertSame(['fluxx:workflow:customer_sync', 'loopline', 3, 2, 1], [$rows[0]['end'], $rows[0]['target'], $rows[0]['sends'], $rows[0]['failures'], $rows[0]['held']]);
        self::assertSame([null, null, 'parcelway'], [$rows[1]['end'], $rows[1]['cause'], $rows[1]['target']]);
    }

    private function send(string $partner, ?string $cause, ?Category $category = null, ?string $code = null): void
    {
        $this->log->record(new Send(
            id: bin2hex(random_bytes(8)),
            partner: $partner,
            channel: 'http',
            method: 'POST',
            url: 'https://partner.example/x',
            endpoint: '/x',
            status: null === $category ? 200 : 400,
            category: $category,
            errorCode: $code,
            errorMessage: null,
            durationMs: 50,
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable('-5 minutes'),
            cause: $cause,
        ));
    }
}
