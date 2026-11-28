<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Writes the buffered sends at the end of a request, a command, or a message handled by a worker.
 *
 * @internal
 */
final readonly class FlushSendLog implements EventSubscriberInterface
{
    public function __construct(private SendLogInterface $log)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Messenger's events are named by class; Messenger itself is optional.
        return [
            'kernel.terminate' => 'flush',
            'console.terminate' => 'flush',
            'Symfony\Component\Messenger\Event\WorkerMessageHandledEvent' => 'flush',
            'Symfony\Component\Messenger\Event\WorkerMessageFailedEvent' => 'flush',
        ];
    }

    public function flush(): void
    {
        $this->log->flush();
    }
}
