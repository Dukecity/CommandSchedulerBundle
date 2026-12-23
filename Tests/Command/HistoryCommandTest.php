<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\HistoryCommand;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class HistoryCommandTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    private function runScheduledCommands(int ...$ids): void
    {
        $execution = self::service(CommandSchedulerExecution::class);
        foreach ($ids as $id) {
            $execution->execute(self::findCommand($id, $this->em), 'test');
        }
    }

    public function testAllCommands(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->runScheduledCommands(1, 5);

        $output = $this->executeCommand(HistoryCommand::class)->getDisplay();

        $this->assertStringContainsString('CommandTestOne', $output);
        $this->assertStringContainsString('succeeded', $output);
        $this->assertStringContainsString('CommandTestFive', $output);
        $this->assertStringContainsString('not_allowed', $output);
    }

    public function testOutput(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->runScheduledCommands(1, 5);

        $output = $this->executeCommand(HistoryCommand::class, ['--output' => true])->getDisplay();
        $this->assertStringContainsString('CommandTestFive', $output);
        $this->assertStringContainsString('The command "scheduler:test" is not allowed by the excluded/included commands configuration.'.\PHP_EOL, $output);
        $this->assertStringNotContainsString('#0 ', $output, 'the trace is only in the log file');
        $this->assertStringContainsString('…', $output, 'the end of the output of debug:event-dispatcher');

        $this->assertStringNotContainsString('…', $this->executeCommand(HistoryCommand::class)->getDisplay());
    }

    public function testOneCommandWithLimit(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->runScheduledCommands(1, 1, 5);

        $output = $this->executeCommand(HistoryCommand::class, ['name' => 'CommandTestOne', '--limit' => '1'])->getDisplay();

        $this->assertSame(1, substr_count($output, 'CommandTestOne'));
        $this->assertStringNotContainsString('CommandTestFive', $output);
    }

    public function testNoExecutions(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(HistoryCommand::class)->getDisplay();

        $this->assertStringContainsString('No executions recorded', $output);
    }

    public function testUnknownCommand(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(HistoryCommand::class, ['name' => 'nope'], [], Command::FAILURE)->getDisplay();

        $this->assertStringContainsString('"nope" not found', $output);
    }

    public function testInvalidLimit(): void
    {
        $this->loadScheduledCommandFixtures();

        $this->executeCommand(HistoryCommand::class, ['--limit' => '0'], [], Command::INVALID);
    }

    public function testDisabledHistory(): void
    {
        $command = new HistoryCommand(self::service(ScheduledCommandStore::class));
        $command->setApplication(new Application('Test'));
        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('execution history is disabled', $tester->getDisplay());
    }
}
