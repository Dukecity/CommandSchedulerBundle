<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\StopSchedulerCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

// scheduler:stop and the background mode of scheduler:start are deprecated (removed in 8.0), see SchedulerProcessTest
#[IgnoreDeprecations]
class StartStopSchedulerCommandTest extends AbstractCommandTestCase
{
    private string $pidFile;

    public function setUp(): void
    {
        parent::setUp();

        $pidFile = static::getContainer()->getParameter('dukecity_command_scheduler.pid_file');
        self::assertIsString($pidFile);
        $this->pidFile = $pidFile;
        @mkdir(dirname($this->pidFile), 0775, true);
    }

    protected function tearDown(): void
    {
        // never leave a forked scheduler behind
        if (is_link($this->pidFile)) {
            unlink($this->pidFile);
        }

        if (file_exists($this->pidFile)) {
            $pid = (int) trim((string) file_get_contents($this->pidFile));
            // never signal pid 0 / -1: that would kill the whole process group (including PHPUnit)
            if ($pid > 0) {
                posix_kill($pid, SIGKILL);
            }
            unlink($this->pidFile);
        }

        parent::tearDown();
    }

    /**
     * Test scheduler:start and scheduler:stop.
     */
    public function testStartAndStopScheduler(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // scheduler:start forks, so it must run in its own process and not inside PHPUnit
        $start = $this->createConsoleProcess('scheduler:start');
        $start->mustRun();
        $this->assertStringStartsWith('Command scheduler started in non-blocking mode...', $start->getOutput());
        $this->assertFileExists($this->pidFile);

        $pid = (int) file_get_contents($this->pidFile);
        $this->assertTrue(posix_kill($pid, 0), 'Scheduler process is not running.');

        $output = $this->executeCommand(StopSchedulerCommand::class)->getDisplay();
        $this->assertStringStartsWith('Command scheduler is stopped.', $output);
        $this->assertFileDoesNotExist($this->pidFile);

        // SIGINT is handled (stop after the current run, checked every second): the process must still end
        $deadline = microtime(true) + 5;
        while (posix_kill($pid, 0) && microtime(true) < $deadline) {
            usleep(100_000);
        }
        $this->assertFalse(posix_kill($pid, 0), 'The scheduler process did not stop.');
    }

    /**
     * SIGINT / SIGTERM reach StartSchedulerCommand::handleSignal() through the console application:
     * the scheduler ends normally instead of being killed.
     */
    public function testBlockingSchedulerStopsGracefullyOnSignal(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        $process = new Process([PHP_BINARY, __DIR__.'/../App/process-console', 'scheduler:start', '--blocking', '--env=test']);
        $process->start();
        $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'blocking mode'));

        $process->signal(\SIGTERM);
        $process->wait();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('Command scheduler stopped: signal received', $process->getOutput());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPidFileProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'garbage' => ['not-a-pid'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
    }

    /**
     * An invalid PID file must be removed without sending any signal (pid 0 / -1 = whole process group).
     */
    #[DataProvider('invalidPidFileProvider')]
    public function testStopWithInvalidPidFile(string $content): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        file_put_contents($this->pidFile, $content);

        $output = $this->executeCommand(StopSchedulerCommand::class)->getDisplay();

        $this->assertStringContainsString('Invalid PID file removed.', $output);
        $this->assertFileDoesNotExist($this->pidFile);
    }

    /**
     * The process in the PID file doesn't exist (anymore): the PID file is removed.
     */
    public function testStopWhenProcessIsGone(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        // a valid but non-existent pid (above pid_max on Linux and macOS)
        file_put_contents($this->pidFile, (string) 2147483646);

        $output = $this->executeCommand(StopSchedulerCommand::class)->getDisplay();

        $this->assertStringContainsString('stale PID file removed', $output);
        $this->assertFileDoesNotExist($this->pidFile);
    }

    /**
     * After a crash, kill -9, reboot or container restart the PID of the stale file can belong to an unrelated
     * process of the same user: scheduler:stop must not send it a signal.
     */
    public function testStopNeverSignalsTheProcessOfAStalePidFile(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        $unrelated = new Process(['sleep', '30']);
        $unrelated->start();

        try {
            file_put_contents($this->pidFile, (string) $unrelated->getPid());

            $output = $this->executeCommand(StopSchedulerCommand::class)->getDisplay();

            $this->assertStringContainsString('Command scheduler is not running, stale PID file removed.', $output);
            $this->assertFileDoesNotExist($this->pidFile);
            usleep(200_000);
            $this->assertTrue($unrelated->isRunning(), 'The unrelated process got a signal.');
        } finally {
            $unrelated->stop(0);
        }
    }

    /**
     * A stale PID file whose PID belongs to a running, unrelated process must not block scheduler:start.
     */
    public function testStartReplacesAStalePidFile(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        $this->loadScheduledCommandFixtures();

        // the PHPUnit process is alive, but holds no lock on the file
        file_put_contents($this->pidFile, (string) getmypid());

        $start = $this->createConsoleProcess('scheduler:start');
        $start->mustRun();

        $this->assertStringStartsWith('Command scheduler started in non-blocking mode...', $start->getOutput());
        $pid = (int) file_get_contents($this->pidFile);
        $this->assertNotSame(getmypid(), $pid);
        $this->assertTrue(posix_kill($pid, 0), 'Scheduler process is not running.');

        // the new scheduler holds the lock: it is stopped with a signal
        $this->assertStringStartsWith('Command scheduler is stopped.', $this->executeCommand(StopSchedulerCommand::class)->getDisplay());
    }

    public function testPidFileIsNotInTheTempDirByDefault(): void
    {
        $tempDir = sys_get_temp_dir();
        $this->assertNotSame('', $tempDir);
        $this->assertStringStartsNotWith($tempDir, $this->pidFile);
    }

    /**
     * A symlinked PID file (e.g. planted by another user) must never be followed: no signal is sent.
     */
    public function testStopRefusesSymlinkedPidFile(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        $target = tempnam(dirname($this->pidFile), 'pid-target');
        file_put_contents($target, (string) getmypid());
        symlink($target, $this->pidFile);

        try {
            $this->executeCommand(StopSchedulerCommand::class, [], [], 1);
            $this->fail('A symlinked PID file must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('is not a regular file', $e->getMessage());
        } finally {
            unlink($this->pidFile);
            unlink($target);
        }
    }

    /**
     * scheduler:start never follows a symlink at the PID file location (it would overwrite the target).
     */
    public function testStartRefusesSymlinkedPidFile(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        $target = tempnam(dirname($this->pidFile), 'pid-target');
        file_put_contents($target, 'keep');
        symlink($target, $this->pidFile);

        try {
            $start = $this->createConsoleProcess('scheduler:start');
            $start->run();

            $this->assertFalse($start->isSuccessful());
            $this->assertStringContainsString('is not a regular file', $start->getErrorOutput().$start->getOutput());
            $this->assertSame('keep', file_get_contents($target));
        } finally {
            unlink($this->pidFile);
            unlink($target);
        }
    }

    /**
     * A second scheduler:start must not replace the PID file of a running scheduler.
     */
    public function testStartRefusesWhenAlreadyRunning(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        // the PHPUnit process itself is "the running scheduler": it holds the lock of the PID file
        file_put_contents($this->pidFile, (string) getmypid());
        $lock = fopen($this->pidFile, 'r+');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        try {
            $start = $this->createConsoleProcess('scheduler:start');
            $start->run();

            $this->assertFalse($start->isSuccessful());
            $this->assertStringContainsString('already running', $start->getErrorOutput().$start->getOutput());
            $this->assertSame((string) getmypid(), file_get_contents($this->pidFile));
        } finally {
            fclose($lock);
            unlink($this->pidFile);
        }
    }

    /**
     * A PID file owned by another user (e.g. root) is never trusted: no signal is sent.
     */
    public function testStopRefusesPidFileOfAnotherUser(): void
    {
        if (!extension_loaded('pcntl') || !function_exists('posix_geteuid')) {
            self::markTestSkipped('The pcntl and posix extensions are required.');
        }

        // a regular file that always exists and belongs to root
        $foreignFile = '/etc/hosts';
        if (!is_file($foreignFile) || is_link($foreignFile) || fileowner($foreignFile) === posix_geteuid()) {
            self::markTestSkipped(sprintf('Needs "%s" as a regular file owned by another user.', $foreignFile));
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is owned by another user');

        (new CommandTester(new StopSchedulerCommand($foreignFile)))->execute([]);
    }

    public function testStopWhenNotRunning(): void
    {
        $output = $this->executeCommand(StopSchedulerCommand::class)->getDisplay();

        $this->assertStringContainsString('Command scheduler is not running', $output);
    }

    private function createConsoleProcess(string $command): Process
    {
        $code = sprintf(
            'require %s; exit((new %s(new %s()))->run(new %s(["console", %s])));',
            var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true),
            \Symfony\Bundle\FrameworkBundle\Console\Application::class,
            \App\Tests\App\AppKernel::class,
            \Symfony\Component\Console\Input\ArgvInput::class,
            var_export($command, true),
        );

        $process = new Process([PHP_BINARY, '-r', $code]);
        $process->setTimeout(30);

        return $process;
    }
}
