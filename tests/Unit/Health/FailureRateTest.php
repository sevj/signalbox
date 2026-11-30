<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Health;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Error\Category;
use Signalbox\Health\HealthCheck;
use Signalbox\Health\HealthChecks;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class FailureRateTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testAQuotaRespectedAndRefusedContentsLeaveThePartnerHealthy(): void
    {
        $this->sends(10, null, 201);
        $this->sends(3, Category::Quota, null, Send::HELD);   // held before the partner: never sent
        $this->sends(2, Category::Quota, 429);                 // the partner asked to wait
        $this->sends(2, Category::Rejected, 422, 'INVALID_EMAIL');

        $check = $this->failures();

        self::assertSame(HealthCheck::OK, $check->status);
        self::assertSame(14, $check->parameters['%calls%'], 'The held calls never reached the partner.');
        self::assertSame(0, $check->parameters['%failed%']);
    }

    public function testFailuresOnThePartnersSideStillCount(): void
    {
        $this->sends(8, null, 201);
        $this->sends(1, Category::PartnerFailure, 503);
        $this->sends(1, Category::Network, null);
        $this->sends(1, Category::Auth, 401);
        $this->sends(1, Category::UnexpectedResponse, 200);

        $check = $this->failures();

        self::assertSame(HealthCheck::CRITICAL, $check->status);
        self::assertSame(4, $check->parameters['%failed%']);
        self::assertSame(12, $check->parameters['%calls%']);
    }

    private function failures(): HealthCheck
    {
        $settings = ['base_uri' => 'https://crm.example', 'timeout' => null, 'auth_type' => 'none', 'expires_at' => null, 'bodies' => 'none', 'request_id_header' => null, 'health_path' => null, 'message_paths' => [], 'code_paths' => [], 'renew_before' => 60];
        $factory = (new \ReflectionClass(PartnerClientFactory::class))->newInstanceWithoutConstructor();
        $checks = new HealthChecks($this->connection, new PartnerRegistry(['crm' => $settings], new ServiceLocator([]), $factory));

        foreach ($checks->all() as $check) {
            if ('failures.crm' === $check->id) {
                return $check;
            }
        }

        self::fail('No failure rate check for crm.');
    }

    private function sends(int $count, ?Category $category, ?int $status, ?string $code = null): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->log->record(new Send(
                id: bin2hex(random_bytes(8)),
                partner: 'crm',
                channel: 'http',
                method: 'POST',
                url: 'https://crm.example/contacts',
                endpoint: '/contacts',
                status: $status,
                category: $category,
                errorCode: $code,
                errorMessage: null === $category ? null : 'failed',
                durationMs: 120,
                attempts: 1,
                requestId: null,
                sentAt: new \DateTimeImmutable('-5 minutes'),
            ));
        }
        $this->log->flush();
    }
}
