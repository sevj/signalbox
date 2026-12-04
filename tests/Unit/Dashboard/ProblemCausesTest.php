<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Board;
use Signalbox\Error\Category;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class ProblemCausesTest extends TestCase
{
    public function testEachProblemListedTellsItsCallersAndTheMostFrequentOne(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($connection))->apply();
        $log = new DbalSendLog($connection, new Problems($connection));
        foreach ([['/contacts', 'fluxx:run:1'], ['/contacts', 'fluxx:run:2'], ['/contacts', 'fluxx:run:2'], ['/contacts', null], ['/orders', null]] as $i => [$endpoint, $cause]) {
            $log->record(new Send('s'.$i, 'crm', 'http', 'POST', 'https://crm.test'.$endpoint, $endpoint, 400, Category::Rejected, 'bad', 'Refused', 10, 1, null, new \DateTimeImmutable('-'.(10 - $i).' minutes'), $cause));
        }
        $log->flush();

        $board = new Board($connection, new PartnerRegistry([], new ServiceLocator([]), (new \ReflectionClass(PartnerClientFactory::class))->newInstanceWithoutConstructor()));
        $rows = array_column($board->problems([], new \DateTimeImmutable()), null, 'endpoint');

        self::assertSame([2, 'fluxx:run:2'], [$rows['/contacts']['causes'], $rows['/contacts']['top_cause']]);
        self::assertSame([0, null], [$rows['/orders']['causes'], $rows['/orders']['top_cause']], 'no cause was recorded');
    }
}
