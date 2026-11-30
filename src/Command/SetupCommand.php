<?php

declare(strict_types=1);

namespace Signalbox\Command;

use Signalbox\Log\SignalboxSchema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Signalbox's tables alone; `switchyard:setup` does the same for every installed product.
 *
 * @internal
 */
#[AsCommand('signalbox:setup', 'Create or update the Signalbox tables')]
final readonly class SetupCommand
{
    public function __construct(private SignalboxSchema $schema)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Print the SQL instead of running it, to put it in a migration')] bool $dumpSql = false,
    ): int {
        $sql = $dumpSql ? $this->schema->pendingSql() : $this->schema->apply();

        if ([] === $sql) {
            $io->success('The Signalbox tables are up to date.');

            return Command::SUCCESS;
        }

        if ($dumpSql) {
            $io->writeln(array_map(static fn (string $statement): string => $statement.';', $sql));

            return Command::SUCCESS;
        }

        $io->success(\sprintf('%d statement%s run.', \count($sql), 1 === \count($sql) ? '' : 's'));

        return Command::SUCCESS;
    }
}
