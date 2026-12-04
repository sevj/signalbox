<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * Counts the queries sent to the database.
 */
final class CountingMiddleware implements Middleware
{
    public int $queries = 0;

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly CountingMiddleware $counter)
            {
                parent::__construct($driver);
            }

            public function connect(#[\SensitiveParameter] array $params): DriverConnection
            {
                return new class(parent::connect($params), $this->counter) extends AbstractConnectionMiddleware {
                    public function __construct(DriverConnection $connection, private readonly CountingMiddleware $counter)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        ++$this->counter->queries;

                        return parent::prepare($sql);
                    }

                    public function query(string $sql): Result
                    {
                        ++$this->counter->queries;

                        return parent::query($sql);
                    }
                };
            }
        };
    }
}
