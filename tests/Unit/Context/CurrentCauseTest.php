<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Context;

use PHPUnit\Framework\TestCase;
use Signalbox\Context\CurrentCause;
use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Correlation\CurrentWorkProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

final class CurrentCauseTest extends TestCase
{
    public function testTheProviderOfTheCauseNamesItsUnitOfWork(): void
    {
        $step = new class implements CurrentCauseProviderInterface, CurrentWorkProviderInterface {
            public function currentCause(): ObjectReference
            {
                return new ObjectReference('fluxx', 'step', '412/hubspot_company_write');
            }

            public function currentWork(): ObjectReference
            {
                return new ObjectReference('fluxx', 'run', '412');
            }
        };

        self::assertSame(['fluxx:step:412/hubspot_company_write', 'fluxx:run:412'], (new CurrentCause([$this->none(), $step]))->now());
    }

    public function testACauseWithoutAUnitOfWorkIsItsOwn(): void
    {
        $call = new class implements CurrentCauseProviderInterface {
            public function currentCause(): ObjectReference
            {
                return new ObjectReference('tollbooth', 'call', '01JD');
            }
        };

        self::assertSame(['tollbooth:call:01JD', 'tollbooth:call:01JD'], (new CurrentCause([$call]))->now());
        self::assertSame('tollbooth:call:01JD', (new CurrentCause([$call]))->current());
    }

    public function testAFailingProviderIsSkipped(): void
    {
        $failing = new class implements CurrentCauseProviderInterface, CurrentWorkProviderInterface {
            public function currentCause(): ObjectReference
            {
                return new ObjectReference('fluxx', 'step', '412/a');
            }

            public function currentWork(): ObjectReference
            {
                throw new \RuntimeException('No run.');
            }
        };

        self::assertSame([null, null], (new CurrentCause([$failing, $this->none()]))->now());
    }

    private function none(): CurrentCauseProviderInterface
    {
        return new class implements CurrentCauseProviderInterface {
            public function currentCause(): ?ObjectReference
            {
                return null;
            }
        };
    }
}
