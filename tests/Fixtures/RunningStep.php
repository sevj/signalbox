<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * Another product's object running in the test kernel, as Fluxx's StepCause would answer: none until a test sets it.
 */
final class RunningStep implements CurrentCauseProviderInterface
{
    public ?ObjectReference $cause = null;

    public function currentCause(): ?ObjectReference
    {
        return $this->cause;
    }
}
