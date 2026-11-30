<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Suite\SignalboxNavigation;
use Signalbox\Log\BlockedAddresses;
use Signalbox\Log\SignalboxSchema;

final class SignalboxNavigationTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
    }

    public function testTheBlockedAddressesHideWithoutMailOrSms(): void
    {
        self::assertContains('signalbox_blocked', $this->routes(new SignalboxNavigation($this->connection)));
        self::assertNotContains('signalbox_blocked', $this->routes(new SignalboxNavigation($this->connection, null, false)));
    }

    public function testTheBlockedAddressesStayWhileSomeAreBlocked(): void
    {
        (new BlockedAddresses($this->connection))->block('anna@example.com', 'mail', BlockedAddresses::OPERATOR, null, 'admin');

        self::assertContains('signalbox_blocked', $this->routes(new SignalboxNavigation($this->connection, null, false)));
    }

    /**
     * @return list<string>
     */
    private function routes(SignalboxNavigation $navigation): array
    {
        $routes = [];
        foreach ($navigation->sections() as $section) {
            foreach ($section->items as $item) {
                $routes[] = $item->route;
            }
        }

        return $routes;
    }
}
