<?php

/** @noinspection ALL */

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use App\Tests\App\ExecutionEventRecorder;
use Dukecity\CommandSchedulerBundle\Command\ExecuteCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Symfony\Component\Console\Command\Command;

/**
 * Class ExecuteCommandTest.
 */
class ExecuteCommandTest extends AbstractCommandTest
{
    /**
     * Test scheduler:execute without option.
     */
    public function testExecute()
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // the fixture "CommandTestFive" (scheduler:test) is excluded by the test configuration: the run fails
        $output = $this->executeCommand(ExecuteCommand::class, [], expectedExitCode: Command::FAILURE)->getDisplay();

        $this->assertStringContainsString('Start : Execute', $output);
        $this->assertStringContainsString('CommandTestFive: NOT ALLOWED', $this->normalize($output));
        $this->assertStringContainsString('CommandTestOne: debug:container', $output);
        $this->assertStringContainsString('CommandTestFour: debug:router', $output);

        // the second call should show that no commands needs exceution
        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();
        $this->assertStringContainsString('Nothing to do', $output);
    }

    /**
     * Test scheduler:execute without option.
     */
    public function testExecuteWithNoOutput()
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(ExecuteCommand::class, ['--no-output' => true], expectedExitCode: Command::FAILURE)->getDisplay();

        $this->assertEquals('', $output);

        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();
        $this->assertStringContainsString('Nothing to do', $output);
    }

    /**
     * Test scheduler:execute with --dump option.
     */
    public function testExecuteWithDump()
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(ExecuteCommand::class, ['--dump' => true])->getDisplay();

        $this->assertStringContainsString('Start : Dump', $output);
        $this->assertStringContainsString('CommandTestOne:', $output);
        $this->assertStringContainsString('CommandTestFour:', $output);
    }

    /**
     * A command locked by another process after scheduler:execute selected it is reported as skipped.
     */
    public function testCommandLockedDuringRunIsSkipped(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->disableNotAllowedFixture();

        // when the first command starts, another scheduler locks "CommandTestFour" (id 4)
        $connection = $this->em->getConnection();
        static::getContainer()->get(ExecutionEventRecorder::class)->on(SchedulerCommandPreExecutionEvent::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE scheduled_command SET locked = 1 WHERE id = 4');
        });

        // a command locked by another process is no failure: exit code 0
        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();

        $this->assertStringContainsString('CommandTestFour: SKIPPED (locked by another process)', $output);
        $this->assertStringContainsString('CommandTestOne: debug:container', $output);

        $this->em->clear();
        $this->assertTrue($this->em->find(ScheduledCommand::class, 4)->isLocked(), 'lock of the other process is kept');
    }

    /**
     * Cron, systemd or CI can detect a failed scheduled command by the exit code.
     */
    public function testExitCodeIsZeroOnlyIfEveryCommandSucceeded(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->disableNotAllowedFixture();

        $this->executeCommand(ExecuteCommand::class);

        $command = $this->em->find(ScheduledCommand::class, 1);
        $command->setCommand('app:does-not-exist')->setExecuteImmediately(true);
        $this->em->flush();

        $output = $this->executeCommand(ExecuteCommand::class, [], expectedExitCode: Command::FAILURE)->getDisplay();
        $this->assertStringContainsString('CommandTestOne: COMMAND NOT FOUND', $this->normalize($output));
    }

    /**
     * The fixture "CommandTestFive" (scheduler:test) is excluded by the test configuration.
     */
    private function disableNotAllowedFixture(): void
    {
        $this->em->find(ScheduledCommand::class, 5)->setDisabled(true);
        $this->em->flush();
    }

    /**
     * A cron expression that never matches (stored without validation: SQL, old data, cron library upgrade) used to
     * throw a RuntimeException and stop scheduler:execute before any command ran. It is skipped, the others run.
     */
    public function testNeverMatchingCronExpressionDoesNotStopTheOtherCommands(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->disableNotAllowedFixture();
        $this->em->getConnection()->executeStatement("UPDATE scheduled_command SET cron_expression = '0 0 30 2 *' WHERE id = 1");

        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();

        $this->assertStringContainsString('CommandTestFour: debug:router', $output);
        $this->assertStringNotContainsString('CommandTestOne', $output);
    }
}
