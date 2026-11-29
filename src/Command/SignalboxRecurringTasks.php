<?php

declare(strict_types=1);

namespace Signalbox\Command;

use Switchyard\Contracts\Schedule\RecurringTask;
use Switchyard\Contracts\Schedule\RecurringTaskProviderInterface;

/**
 * Signalbox's maintenance, for Headway to run instead of a host crontab.
 *
 * @internal
 */
final readonly class SignalboxRecurringTasks implements RecurringTaskProviderInterface
{
    public function recurringTasks(): array
    {
        return [
            new RecurringTask('signalbox.maintain', 'Resolve quiet problems, prune the send log', 'signalbox:maintain', '*/5 * * * *', description: 'Resolves the problems with no failure for a while and deletes the sends past their retention.'),
        ];
    }
}
