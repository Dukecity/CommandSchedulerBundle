<?php

/** @noinspection ALL */

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use App\Tests\App\ExecutionEventRecorder;
use Dukecity\CommandSchedulerBundle\Command\ExecuteCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\SemaphoreStore;

/**
 * Class ExecuteCommandTest.
 */
class ExecuteCommandTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    /**
     * Test scheduler:execute without option.
     */
    public function testExecute(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // the fixture "CommandTestFive" (scheduler:test) is excluded by the test configuration: the run fails
        $output = $this->executeCommand(ExecuteCommand::class, [], expectedExitCode: Command::FAILURE)->getDisplay();

        $this->assertStringContainsString('Start : Execute', $output);
        $this->assertStringContainsString('CommandTestFive: NOT ALLOWED', $this->normalize($output));
        $this->assertStringContainsString('CommandTestOne: debug:event-dispatcher', $output);
        $this->assertStringContainsString('CommandTestFour: debug:router', $output);

        // the second call should show that no commands needs exceution
        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();
        $this->assertStringContainsString('Nothing to do', $output);
    }

    /**
     * Test scheduler:execute without option.
     */
    public function testExecuteWithNoOutput(): void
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
    public function testExecuteWithDump(): void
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
        self::service(ExecutionEventRecorder::class)->on(SchedulerCommandPreExecutionEvent::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE scheduled_command SET locked = TRUE WHERE id = 4');
        });

        // a command locked by another process is no failure: exit code 0
        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();

        $this->assertStringContainsString('CommandTestFour: SKIPPED (locked by another process)', $output);
        $this->assertStringContainsString('CommandTestOne: debug:event-dispatcher', $output);

        $this->em->clear();
        $this->assertTrue(self::findCommand(4, $this->em)->isLocked(), 'lock of the other process is kept');
    }

    /**
     * The due commands are selected once and run one after the other: a command disabled meanwhile (GUI, CLI) is
     * skipped.
     */
    public function testCommandDisabledDuringRunIsSkipped(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->disableNotAllowedFixture();

        // when the first command starts, "CommandTestFour" (id 4) is disabled in the GUI
        $connection = $this->em->getConnection();
        self::service(ExecutionEventRecorder::class)->on(SchedulerCommandPreExecutionEvent::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE scheduled_command SET disabled = TRUE, version = version + 1 WHERE id = 4');
        });

        $output = $this->normalize($this->executeCommand(ExecuteCommand::class)->getDisplay());

        $this->assertStringContainsString('CommandTestFour: SKIPPED (no longer due', $output);
        $this->assertStringContainsString('CommandTestOne: debug:event-dispatcher', $output);

        $this->em->clear();
        $command = self::findCommand(4, $this->em);
        $this->assertSame(-1, $command->getLastReturnCode(), 'not run');
        $this->assertFalse($command->isLocked());
    }

    /**
     * Two schedulers (e.g. on two hosts): while this one runs the first command, the other one runs and finishes
     * "CommandTestFour". It must not run a second time.
     */
    public function testCommandRunByAnotherSchedulerMeanwhileIsSkipped(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->disableNotAllowedFixture();

        self::findCommand(4, $this->em)->setExecuteImmediately(false)->setCronExpression('0 0 * * *')->setLastExecution(new \DateTimeImmutable('-2 days'));
        $this->em->flush();

        $connection = $this->em->getConnection();
        self::service(ExecutionEventRecorder::class)->on(SchedulerCommandPreExecutionEvent::class, static function () use ($connection): void {
            $connection->executeStatement(
                'UPDATE scheduled_command SET last_execution = :now, last_return_code = 0, version = version + 1 WHERE id = 4',
                ['now' => new \DateTimeImmutable()->format('Y-m-d H:i:s')]
            );
        });

        $output = $this->normalize($this->executeCommand(ExecuteCommand::class)->getDisplay());

        $this->assertStringContainsString('CommandTestFour: SKIPPED (no longer due', $output);
        $this->assertStringNotContainsString('CommandTestFour: debug:router', $output);
    }

    /**
     * Cron, systemd or CI can detect a failed scheduled command by the exit code.
     */
    public function testExitCodeIsZeroOnlyIfEveryCommandSucceeded(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->disableNotAllowedFixture();

        $this->executeCommand(ExecuteCommand::class);

        $command = self::findCommand(1, $this->em);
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
        self::findCommand(5, $this->em)->setDisabled(true);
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

    public function testFailedCommandIsReported(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->disableNotAllowedFixture();
        self::findCommand(1, $this->em)->setCommand('debug:event-dispatcher')->setArguments('--unknown-option')->setExecuteImmediately(true);
        $this->em->flush();

        $output = $this->executeCommand(ExecuteCommand::class, [], expectedExitCode: Command::FAILURE)->getDisplay();

        $this->assertStringContainsString('CommandTestOne: ERROR -1: debug:event-dispatcher', $this->normalize($output));
    }

    /**
     * Another scheduler:execute of this application is still running on this host: nothing is executed, no failure.
     */
    public function testParallelRunIsRefused(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->executeWhileLocked($this->cacheDir());

        $this->assertStringContainsString('The command is already running in another process.', $output);
        $this->assertSame([], self::service(ExecutionEventRecorder::class)->events);
    }

    /**
     * The lock is not shared with other applications (or environments) on the same host.
     */
    public function testRunOfAnotherApplicationDoesNotBlock(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->disableNotAllowedFixture();

        $output = $this->executeWhileLocked($this->cacheDir().'/other-app');

        $this->assertStringNotContainsString('The command is already running in another process.', $output);
        $this->assertNotSame([], self::service(ExecutionEventRecorder::class)->events);
    }

    /**
     * %kernel.cache_dir%: the resolved path, unlike KernelInterface::getCacheDir().
     */
    private function cacheDir(): string
    {
        $cacheDir = self::getContainer()->getParameter('kernel.cache_dir');
        $this->assertIsString($cacheDir);

        return $cacheDir;
    }

    /**
     * Run scheduler:execute while the application with this cache directory holds its lock (Symfony's LockableTrait).
     */
    private function executeWhileLocked(string $cacheDir): string
    {
        $lock = new LockFactory(SemaphoreStore::isSupported() ? new SemaphoreStore() : new FlockStore())->createLock(ExecuteCommand::lockName($cacheDir));
        $this->assertTrue($lock->acquire());

        try {
            return $this->executeCommand(ExecuteCommand::class)->getDisplay();
        } finally {
            $lock->release();
        }
    }
}
