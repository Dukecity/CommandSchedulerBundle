<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use App\Tests\App\FunctionMock;
use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Command\StartSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Command\StopSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * scheduler:start / scheduler:stop: the forked child and failing system calls, with replaced system functions. Real
 * processes and signals: see StartStopSchedulerCommandTest.
 */
#[RunTestsInSeparateProcesses]
// the background mode and scheduler:stop are deprecated (removed in 8.0): see the deprecation tests
#[IgnoreDeprecations]
class SchedulerProcessTest extends TestCase
{
    private const string COMMAND_NAMESPACE = 'Dukecity\CommandSchedulerBundle\Command';

    private string $dir;
    private string $pidFile;
    private int $runs = 0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/command-scheduler-'.bin2hex(random_bytes(6));
        $this->pidFile = $this->dir.'/var/scheduler.pid';

        $this->replace('extension_loaded', static fn (): bool => true);
        $this->replace('posix_setsid', static fn (): int => 1);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    private function replace(string $function, \Closure $callback): void
    {
        FunctionMock::replace(self::COMMAND_NAMESPACE, $function, $callback);
    }

    private function start(): CommandTester
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $store = $this->createStub(ScheduledCommandStore::class);
        $store->method('getEntityManager')->willReturn($entityManager);

        $start = new class($store, $this->pidFile, new MockClock('2026-01-01 10:00:30')) extends StartSchedulerCommand {
            protected function terminate(): never
            {
                throw new \RuntimeException('child terminated');
            }
        };

        // the attribute #[AsCommand] is not inherited
        $start->setName('scheduler:start');

        $application = new Application();
        $application->addCommand($start);
        $application->addCommand(new class(function (): void {
            ++$this->runs;
        }) extends Command {
            public function __construct(private readonly \Closure $onRun)
            {
                parent::__construct('scheduler:execute');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                ($this->onRun)();

                return self::SUCCESS;
            }
        });

        return new CommandTester($start);
    }

    private function assertStartFails(string $message): void
    {
        try {
            $this->start()->execute(['--max-runs' => '2']);
            $this->fail('scheduler:start must fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testParentWritesThePidOfTheChild(): void
    {
        $this->replace('pcntl_fork', static fn (): int => 4242);

        $tester = $this->start();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('started in non-blocking mode', $tester->getDisplay());
        $this->assertSame('4242', file_get_contents($this->pidFile));
        $this->assertSame(0, $this->runs, 'only the child runs the scheduler');
    }

    /**
     * The child stopped by a limit removes its PID file and never returns into the caller.
     */
    public function testChildRunsTheSchedulerAndRemovesItsPidFile(): void
    {
        $this->replace('pcntl_fork', function (): int {
            // the parent
            file_put_contents($this->pidFile, (string) getmypid());

            return 0;
        });

        $this->assertStartFails('child terminated');
        $this->assertSame(2, $this->runs);
        $this->assertFileDoesNotExist($this->pidFile);
    }

    public function testChildKeepsThePidFileOfAnotherScheduler(): void
    {
        $this->replace('pcntl_fork', function (): int {
            file_put_contents($this->pidFile, '4242');

            return 0;
        });

        $this->assertStartFails('child terminated');
        $this->assertSame('4242', file_get_contents($this->pidFile));
    }

    /**
     * scheduler:stop removes the PID file: the child ends before the next run.
     */
    public function testChildStopsWhenThePidFileIsRemoved(): void
    {
        $this->replace('pcntl_fork', function (): int {
            unlink($this->pidFile);

            return 0;
        });

        $this->assertStartFails('child terminated');
        $this->assertSame(0, $this->runs);
    }

    /**
     * Nobody holds the lock of the PID file (crash, reboot): it is replaced.
     */
    public function testStalePidFileIsReplaced(): void
    {
        $this->replace('pcntl_fork', static fn (): int => 4242);
        new Filesystem()->dumpFile($this->pidFile, '1111');

        $this->assertSame(Command::SUCCESS, $this->start()->execute([]));
        $this->assertSame('4242', file_get_contents($this->pidFile));
    }

    public function testRunningSchedulerIsNotReplaced(): void
    {
        new Filesystem()->dumpFile($this->pidFile, '1111');
        $lock = fopen($this->pidFile, 'r+');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        $this->assertStartFails('The command scheduler is already running (PID 1111).');
        $this->assertSame('1111', file_get_contents($this->pidFile));

        fclose($lock);
    }

    public function testChildMustBecomeSessionLeader(): void
    {
        $this->replace('pcntl_fork', static fn (): int => 0);
        $this->replace('posix_setsid', static fn (): int => -1);

        $this->assertStartFails('Unable to set the child process as session leader.');
        $this->assertSame(0, $this->runs);
    }

    public function testFailingForkRemovesThePidFile(): void
    {
        $this->replace('pcntl_fork', static fn (): int => -1);

        $this->assertStartFails('Unable to start the cron process.');
        $this->assertFileDoesNotExist($this->pidFile);
    }

    public function testPidFileCannotBeWritten(): void
    {
        $this->replace('pcntl_fork', static fn (): int => 4242);
        $this->replace('fwrite', static fn (): bool => false);

        $this->assertStartFails('Unable to write the process file.');
    }

    public function testPidFileCannotBeLocked(): void
    {
        $this->replace('flock', static fn (): bool => false);

        $this->assertStartFails('Unable to lock the process file');
    }

    public function testPidFileCannotBeCreated(): void
    {
        // longer than any file system allows
        $this->pidFile = $this->dir.'/'.str_repeat('x', 300).'.pid';

        $this->assertStartFails('Unable to create the process file');
    }

    public function testDirectoryOfThePidFileCannotBeCreated(): void
    {
        new Filesystem()->dumpFile($this->dir.'/var', 'not a directory');

        $this->assertStartFails('Unable to create the directory of the process file');
    }

    public function testBackgroundModeIsDeprecated(): void
    {
        $this->replace('pcntl_fork', static fn (): int => 4242);
        $this->expectUserDeprecationMessage('Since dukecity/command-scheduler-bundle 7.0: '.StartSchedulerCommand::FORK_DEPRECATION);

        $tester = $this->start();
        $tester->execute([], ['capture_stderr_separately' => true]);

        $this->assertStringContainsString('is deprecated and will be removed in 8.0', $tester->getErrorOutput());
        $this->assertStringNotContainsString('deprecated', $tester->getDisplay(), 'the warning goes to stderr');
    }

    public function testBlockingModeIsNotDeprecated(): void
    {
        $tester = $this->start();
        $tester->execute(['--blocking' => true, '--max-runs' => '1'], ['capture_stderr_separately' => true]);

        $this->assertSame('', $tester->getErrorOutput());
    }

    public function testStopIsDeprecated(): void
    {
        $this->expectUserDeprecationMessage('Since dukecity/command-scheduler-bundle 7.0: '.StopSchedulerCommand::DEPRECATION);

        $tester = new CommandTester(new StopSchedulerCommand($this->pidFile));
        $tester->execute([], ['capture_stderr_separately' => true]);

        $this->assertStringContainsString('scheduler:stop is deprecated', $tester->getErrorOutput());
        $this->assertStringContainsString('not running', $tester->getDisplay());
    }

    public function testStartRequiresPcntl(): void
    {
        $this->replace('extension_loaded', static fn (): bool => false);

        $this->assertStartFails('needs the pcntl extension');
        $this->assertFileDoesNotExist($this->pidFile);
    }

    public function testStopRequiresPcntl(): void
    {
        $this->replace('extension_loaded', static fn (): bool => false);
        new Filesystem()->dumpFile($this->pidFile, '4242');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('needs the pcntl extension');

        new CommandTester(new StopSchedulerCommand($this->pidFile))->execute([]);
    }

    /**
     * The PID file can't be opened to check its lock: the scheduler is assumed to be running. The signal can't be
     * sent: without its PID file the scheduler stops before the next run.
     */
    public function testStopRemovesThePidFileIfTheSignalCannotBeSent(): void
    {
        $signals = [];
        $this->replace('fopen', static fn (): bool => false);
        $this->replace('posix_kill', static function (int $pid, int $signal) use (&$signals): bool {
            $signals[] = [$pid, $signal];

            return false;
        });
        new Filesystem()->dumpFile($this->pidFile, '4242');

        $tester = new CommandTester(new StopSchedulerCommand($this->pidFile));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame([[4242, \SIGINT]], $signals);
        $this->assertStringContainsString('Unable to kill command scheduler process.', $tester->getDisplay());
        $this->assertFileDoesNotExist($this->pidFile);
    }

    public function testStopFailsIfNeitherSignalNorPidFileRemovalWorks(): void
    {
        $this->replace('fopen', static fn (): bool => false);
        $this->replace('posix_kill', static fn (): bool => false);
        $this->replace('unlink', static fn (): bool => false);
        new Filesystem()->dumpFile($this->pidFile, '4242');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to stop scheduler.');

        new CommandTester(new StopSchedulerCommand($this->pidFile))->execute([]);
    }
}
