<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Correlation\CurrentWorkProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * Another product's object running in the test kernel, as Fluxx's StepCause would answer, with its run as unit of work: none until a test sets it.
 */
final class RunningStep implements CurrentCauseProviderInterface, CurrentWorkProviderInterface
{
    public ?ObjectReference $cause = null;
    public ?ObjectReference $work = null;

    public function currentCause(): ?ObjectReference
    {
        return $this->cause;
    }

    public function currentWork(): ?ObjectReference
    {
        return $this->work;
    }
}
