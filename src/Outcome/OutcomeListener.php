<?php

declare(strict_types=1);

namespace Signalbox\Outcome;

use Signalbox\Log\Outcomes;
use Switchyard\Contracts\Outcome\DeferredOutcome;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Listens to the partners' later answers (DeferredOutcome, dispatched by Tollbooth or the host) and
 * hands them to the send log.
 *
 * @internal
 */
final readonly class OutcomeListener implements EventSubscriberInterface
{
    public function __construct(private Outcomes $outcomes)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [DeferredOutcome::class => 'onOutcome'];
    }

    public function onOutcome(DeferredOutcome $outcome): void
    {
        $this->outcomes->record($outcome);
    }
}
