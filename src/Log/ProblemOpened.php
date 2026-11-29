<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Psr\EventDispatcher\EventDispatcherInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Signal\SignalEvent;

/**
 * Tells the alerting product that a send opened a problem. A problem takes the id of the send that
 * opened it: a send whose problem id is its own opened it, a later one only joined it.
 *
 * @internal
 */
final readonly class ProblemOpened
{
    public const string TYPE = 'signalbox.problem.opened';

    public function __construct(private ?EventDispatcherInterface $events = null)
    {
    }

    public function tell(Send $send, ?string $problem): void
    {
        if (null === $this->events || null === $problem || $problem !== $send->id || null === $send->category) {
            return;
        }

        $this->events->dispatch(new SignalEvent(
            self::TYPE,
            new ObjectReference('signalbox', 'problem', $problem),
            $send->errorMessage ?? $send->category->value,
            ['partner' => $send->partner, 'category' => $send->category->value, 'endpoint' => $send->method.' '.$send->endpoint, 'status' => (string) $send->status, 'code' => (string) $send->errorCode],
            $send->sentAt,
        ));
    }
}
