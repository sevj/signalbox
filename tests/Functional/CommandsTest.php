<?php

declare(strict_types=1);

namespace Signalbox\Tests\Functional;

use Signalbox\Tests\Fixtures\TestKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CommandsTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        @mkdir(\dirname(TestKernel::database()), 0o777, true);
        @unlink(TestKernel::database());
    }

    public function testSetupShowsItsSqlThenCreatesTheTablesThenHasNothingLeftToDo(): void
    {
        $dump = $this->command('signalbox:setup', ['--dump-sql' => true]);
        self::assertStringContainsString('CREATE TABLE signalbox_send', $dump);

        self::assertMatchesRegularExpression('/\d+ statements run\./', $this->command('signalbox:setup'));
        self::assertStringContainsString('The Signalbox tables are up to date.', $this->command('signalbox:setup'));
    }

    public function testMaintainResolvesAndPrunes(): void
    {
        $this->command('signalbox:setup');

        self::assertStringContainsString('0 problem(s) resolved, 0 send(s) and 0 problem(s) pruned.', $this->command('signalbox:maintain'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function command(string $command, array $input = []): string
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find($command));
        self::assertSame(0, $tester->execute($input), $command);

        return $tester->getDisplay(true);
    }
}
