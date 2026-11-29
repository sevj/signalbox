<?php

declare(strict_types=1);

namespace Signalbox\Command;

use Signalbox\Log\Maintenance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand('signalbox:maintain', 'Resolve the problems that stopped failing and prune the send log')]
final readonly class MaintainCommand
{
    public function __construct(private Maintenance $maintenance)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $done = $this->maintenance->run(new \DateTimeImmutable());
        $io->success(\sprintf('%d problem(s) resolved, %d send(s) and %d problem(s) pruned.', $done['resolved'], $done['pruned_sends'], $done['pruned_problems']));

        return Command::SUCCESS;
    }
}
