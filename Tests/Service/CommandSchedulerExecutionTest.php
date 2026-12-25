<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use App\Tests\App\ExecutionEventRecorder;
use App\Tests\App\TestPaths;
use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Dukecity\CommandSchedulerBundle\Exception\CommandNotAllowedException;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;

class CommandSchedulerExecutionTest extends KernelTestCase
{
    use TypedTestHelpers;

    private EntityManagerInterface $em;
    private CommandSchedulerExecution $execution;
    private ExecutionEventRecorder $recorder;

    protected function setUp(): void
    {
        self::bootKernel();

        self::service(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        $this->em = self::entityManager();
        $this->execution = self::service(CommandSchedulerExecution::class);
        $this->recorder = self::service(ExecutionEventRecorder::class);
    }

    private function reload(int $id): ScheduledCommand
    {
        $this->em->clear();

        return self::findCommand($id, $this->em);
    }

    private function execute(int $id): int
    {
        return $this->execution->execute(self::findCommand($id, $this->em), 'test')->getReturnCode();
    }

    public function testSuccessfulExecutionUnlocksAndStoresReturnCode(): void
    {
        $result = $this->execute(1);

        $this->assertSame(0, $result);
        $command = $this->reload(1);
        $this->assertSame(0, $command->getLastReturnCode());
        $this->assertFalse($command->isLocked());
        $this->assertFalse($command->isExecuteImmediately());
    }

    /**
     * "Execute immediately" requested while the command runs (GUI, scheduler:execute-immediately) used to be reset
     * when the run ended: the request was lost. It is kept and runs the command once more.
     */
    public function testExecuteImmediatelyRequestedDuringTheRunIsKept(): void
    {
        $connection = $this->em->getConnection();
        $this->recorder->on(SchedulerCommandPreExecutionEvent::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE scheduled_command SET execute_immediately = TRUE, version = version + 1 WHERE id = 1');
        });

        $this->execute(1);

        $command = $this->reload(1);
        $this->assertTrue($command->isExecuteImmediately());
        $this->assertFalse($command->isLocked());
    }

    /**
     * A command locked by another process must neither run nor be unlocked.
     */
    public function testLockedCommandIsSkippedAndKeepsItsLock(): void
    {
        // fixture 2 ("CommandTestTwo") is locked
        $before = $this->reload(2);
        $this->assertTrue($before->isLocked());
        $lastReturnCode = $before->getLastReturnCode();

        $result = $this->execute(2);

        $this->assertSame(CommandSchedulerExecution::RESULT_LOCKED, $result);
        $this->assertSame([], $this->recorder->events, 'no execution events for a skipped command');

        $after = $this->reload(2);
        $this->assertTrue($after->isLocked(), 'lock of the other process must be kept');
        $this->assertSame($lastReturnCode, $after->getLastReturnCode());
    }

    /**
     * Command locked between loading it and executing it (e.g. by a scheduler on another host).
     */
    public function testCommandLockedInTheMeantimeIsSkipped(): void
    {
        $command = self::findCommand(1, $this->em);
        $this->assertFalse($command->isLocked());

        $this->em->getConnection()->executeStatement('UPDATE scheduled_command SET locked = TRUE WHERE id = 1');

        $this->assertSame(CommandSchedulerExecution::RESULT_LOCKED, $this->execution->execute($command, 'test')->getReturnCode());
        $this->assertTrue($this->reload(1)->isLocked());
    }

    public function testUnknownCommandFailsAndIsUnlocked(): void
    {
        $command = self::findCommand(1, $this->em);
        $command->setCommand('app:does-not-exist');
        $this->em->flush();

        $result = $this->execute(1);

        $this->assertSame(CommandSchedulerExecution::RESULT_ERROR, $result);
        $after = $this->reload(1);
        $this->assertSame(CommandSchedulerExecution::RESULT_ERROR, $after->getLastReturnCode());
        $this->assertFalse($after->isLocked(), 'a failed command must not stay locked');

        $postEvent = end($this->recorder->events);
        $this->assertInstanceOf(SchedulerCommandPostExecutionEvent::class, $postEvent);
        $this->assertInstanceOf(CommandNotFoundException::class, $postEvent->getException());
        $this->assertSame(ExecutionStatus::CommandNotFound, $postEvent->getExecutionResult()?->status);
    }

    /**
     * config_test.yml excludes the namespace "scheduler" and the command "lint:yaml".
     *
     * @return iterable<string, array{string}>
     */
    public static function notAllowedCommandProvider(): iterable
    {
        yield 'excluded namespace' => ['scheduler:test'];
        yield 'excluded command' => ['lint:yaml'];
        yield 'abbreviation of an excluded command' => ['lint:yam'];
    }

    /**
     * Excluded commands must not run, even if they got into the database without the GUI.
     */
    #[DataProvider('notAllowedCommandProvider')]
    public function testNotAllowedCommandIsNotExecuted(string $commandName): void
    {
        $command = self::findCommand(1, $this->em);
        $command->setCommand($commandName);
        $command->setArguments('');
        $this->em->flush();

        $result = $this->execute(1);

        $this->assertSame(CommandSchedulerExecution::RESULT_ERROR, $result);
        $after = $this->reload(1);
        $this->assertSame(CommandSchedulerExecution::RESULT_ERROR, $after->getLastReturnCode());
        $this->assertFalse($after->isLocked());

        $postEvent = end($this->recorder->events);
        $this->assertInstanceOf(SchedulerCommandPostExecutionEvent::class, $postEvent);
        $this->assertInstanceOf(CommandNotAllowedException::class, $postEvent->getException());
        $this->assertStringContainsString('is not allowed', $postEvent->getException()->getMessage());
        $this->assertSame(ExecutionStatus::NotAllowed, $postEvent->getExecutionResult()?->status);
    }

    public function testInvalidArgumentsFailAndAreUnlocked(): void
    {
        $command = self::findCommand(1, $this->em);
        $command->setArguments('--this-option-does-not-exist');
        $this->em->flush();

        $result = $this->execution->execute(self::findCommand(1, $this->em), 'test');

        $this->assertSame(ExecutionStatus::Error, $result->status);
        $this->assertFalse($result->hasRun());
        $this->assertSame(CommandSchedulerExecution::RESULT_ERROR, $result->getReturnCode());
        $after = $this->reload(1);
        $this->assertSame(CommandSchedulerExecution::RESULT_ERROR, $after->getLastReturnCode());
        $this->assertFalse($after->isLocked());
    }

    public function testExecuteReturnsTheExecutionResult(): void
    {
        $result = $this->execution->execute(self::findCommand(1, $this->em), 'test');

        $this->assertSame(ExecutionStatus::Succeeded, $result->status);
        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->exitCode);
        $this->assertNull($result->exception);

        $postEvent = end($this->recorder->events);
        $this->assertInstanceOf(SchedulerCommandPostExecutionEvent::class, $postEvent);
        $this->assertSame($result, $postEvent->getExecutionResult());
        $this->assertSame(0, $postEvent->getResult());
    }

    public function testExecuteReportsALockedCommand(): void
    {
        // fixture 2 is locked
        $result = $this->execution->execute(self::findCommand(2, $this->em), 'test');

        $this->assertSame(ExecutionStatus::Locked, $result->status);
        $this->assertFalse($result->hasRun());
        $this->assertSame(CommandSchedulerExecution::RESULT_LOCKED, $result->getReturnCode());
    }

    /**
     * An empty "log_path" disables the log files (it used to become "/", the file system root).
     */
    public function testEmptyLogPathWritesNoLogFile(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $execution = new CommandSchedulerExecution(
            self::bootedKernel(),
            '',
            $logger,
            self::service(EventDispatcherInterface::class, 'event_dispatcher'),
            self::service(ManagerRegistry::class, 'doctrine'),
            'default',
            self::service(ScheduledCommandStore::class),
            self::service(ScheduledCommandLocker::class),
        );

        // fixture 1 has the log file "one.log"
        $result = $execution->execute(self::findCommand(1, $this->em), 'test');

        $this->assertTrue($result->isSuccessful());
        $postEvent = end($this->recorder->events);
        $this->assertInstanceOf(SchedulerCommandPostExecutionEvent::class, $postEvent);
        $this->assertInstanceOf(NullOutput::class, $postEvent->getLog());
        // no attempt to create a log file (e.g. "/one.log")
        $this->assertSame([], array_filter($logger->messages, static fn (string $message): bool => str_contains($message, 'log')));
    }

    /**
     * A command that closes the entity manager (e.g. after a database error) must not break the scheduler.
     */
    public function testClosedEntityManagerIsReset(): void
    {
        $this->recorder->on(SchedulerCommandPreExecutionEvent::class, function (): void {
            $this->em->close();
        });

        $result = $this->execute(1);

        $this->assertSame(0, $result);

        $em = self::entityManager();
        $this->assertTrue($em->isOpen());
        $em->clear();
        $command = self::findCommand(1, $em);
        $this->assertSame(0, $command->getLastReturnCode());
        $this->assertFalse($command->isLocked());
    }

    /**
     * The command is edited (GUI, scheduler:disable, ...) while it runs, then the run fails: the release must use the
     * current row, not the entity loaded before the run (stale #[ORM\Version] -> OptimisticLockException, command
     * stays locked forever).
     */
    #[DataProvider('editedWhileRunningProvider')]
    public function testCommandEditedWhileRunningIsUnlocked(string $commandName, int $expectedReturnCode): void
    {
        $command = self::findCommand(1, $this->em);
        $command->setCommand($commandName);
        $this->em->flush();

        $this->recorder->on(SchedulerCommandPreExecutionEvent::class, function (): void {
            // another process edits the row: the version is incremented
            $this->em->getConnection()->executeStatement(
                "UPDATE scheduled_command SET notes = 'edited while running', version = version + 1 WHERE id = 1"
            );
        });

        $result = $this->execute(1);

        $this->assertSame($expectedReturnCode, $result);
        $after = $this->reload(1);
        $this->assertFalse($after->isLocked(), 'a command edited while it was running must not stay locked');
        $this->assertSame($expectedReturnCode, $after->getLastReturnCode());
        $this->assertSame('edited while running', $after->getNotes(), 'the edit must be kept');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function editedWhileRunningProvider(): iterable
    {
        yield 'failed run' => ['app:does-not-exist', CommandSchedulerExecution::RESULT_ERROR];
        yield 'successful run' => ['about', 0];
    }

    private function logDir(): string
    {
        return self::parameter('dukecity_command_scheduler.log_path');
    }

    private function setLogFile(int $id, ?string $logFile, ?string $arguments = null): void
    {
        $command = self::findCommand($id, $this->em);
        $command->setLogFile($logFile);
        if (null !== $arguments) {
            $command->setArguments($arguments);
        }
        $this->em->flush();
    }

    /**
     * The output of the command is appended to its log file in the log directory.
     */
    public function testOutputIsWrittenToLogFile(): void
    {
        (new Filesystem())->mkdir($this->logDir());
        $file = $this->logDir().'/coverage-one.log';
        @unlink($file);
        $this->setLogFile(1, 'coverage-one.log');

        $this->assertSame(0, $this->execute(1));

        $this->assertFileExists($file);
        // fixture 1 runs "debug:event-dispatcher" (--help is only handled by the console application)
        $this->assertStringContainsString('Registered Listeners', (string) file_get_contents($file));
    }

    /**
     * Defense in depth: even a log file name with a path (not validated, e.g. set via the database)
     * is written into the log directory.
     */
    public function testLogFileNeverLeavesTheLogDirectory(): void
    {
        $fs = new Filesystem();
        $fs->mkdir($this->logDir().'/sub');
        $outside = \dirname($this->logDir()).'/coverage-escape.log';
        @unlink($outside);
        @unlink($this->logDir().'/coverage-escape.log');

        $this->setLogFile(1, 'sub/../../coverage-escape');

        $this->assertSame(0, $this->execute(1));

        $this->assertFileDoesNotExist($outside);
        $this->assertFileExists($this->logDir().'/coverage-escape.log', 'basename + ".log" inside the log directory');
    }

    /**
     * A missing log directory is created on demand.
     */
    public function testMissingLogDirectoryIsCreated(): void
    {
        (new Filesystem())->remove($this->logDir());
        $this->setLogFile(1, 'coverage-missing-dir.log');

        $this->assertSame(0, $this->execute(1));
        $this->assertFileExists($this->logDir().'/coverage-missing-dir.log');
    }

    /**
     * The output can contain sensitive data: no access for other users of the host, whatever the umask is.
     */
    public function testLogFilesAreNotAccessibleForOthers(): void
    {
        (new Filesystem())->remove($this->logDir());
        $this->setLogFile(1, 'coverage-permissions.log');
        $file = $this->logDir().'/coverage-permissions.log';

        $umask = umask(0022);
        try {
            $this->assertSame(0, $this->execute(1));
            $this->assertSame(0022, umask(), 'the umask of the process is restored');
        } finally {
            umask($umask);
        }

        $this->assertSame(0750, fileperms($this->logDir()) & 0777);
        $this->assertSame(0640, fileperms($file) & 0777);
    }

    /**
     * Credentials in the message of an exception and arguments in its trace are neither logged nor stored.
     */
    public function testSecretsOfExceptionsAreRedacted(): void
    {
        $command = self::findCommand(1, $this->em);
        $command->setCommand('app:fail')->setArguments('');
        $this->setLogFile(1, 'coverage-secrets.log');
        $file = $this->logDir().'/coverage-secrets.log';
        @unlink($file);

        $this->assertSame(CommandSchedulerExecution::RESULT_ERROR, $this->execute(1));

        $log = (string) file_get_contents($file);
        $execution = self::service(ExecutionHistory::class)->findLatest(1)[0];
        $this->assertSame('No connection to mysql://***@db/app (12 characters)', $execution->getMessage());
        $this->assertStringContainsString('mysql://***@db/app', $log);
        $this->assertStringContainsString('FailCommand->connect()', $log);
        $this->assertStringNotContainsString('s3cret', $log);
        $this->assertStringNotContainsString('s3cret', (string) $execution->getOutput());
    }

    /**
     * A log directory that cannot be created must not break the execution.
     */
    public function testUncreatableLogDirectoryFallsBackToNoLog(): void
    {
        $fs = new Filesystem();
        $fs->remove($this->logDir());
        $fs->dumpFile($this->logDir(), 'not a directory');
        $this->setLogFile(1, 'coverage-missing-dir.log');

        try {
            $this->assertSame(0, $this->execute(1));
            $this->assertFileDoesNotExist($this->logDir().'/coverage-missing-dir.log');
        } finally {
            $fs->remove($this->logDir());
        }
    }

    /**
     * By default the log files are kept apart from the application logs:
     * a log file named like the application log ("test.log") must not write into it.
     */
    public function testDefaultLogDirectoryIsSeparatedFromApplicationLogs(): void
    {
        $kernelLogsDir = self::parameter('kernel.logs_dir');
        $this->assertSame($kernelLogsDir.'/command-scheduler', $this->logDir());

        $appLog = $kernelLogsDir.'/'.self::parameter('kernel.environment').'.log';
        $before = is_file($appLog) ? (string) file_get_contents($appLog) : '';
        $this->setLogFile(1, basename($appLog));

        $this->assertSame(0, $this->execute(1));

        $after = is_file($appLog) ? (string) file_get_contents($appLog) : '';
        $this->assertStringNotContainsString('Registered Listeners', substr($after, strlen($before)));
        $this->assertStringContainsString('Registered Listeners', (string) file_get_contents($this->logDir().'/'.basename($appLog)));
    }

    public function testNoInteractionOptionIsPassed(): void
    {
        $this->setLogFile(1, null, '--help --no-interaction');

        $this->assertSame(0, $this->execute(1));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function errorDumpNameProvider(): iterable
    {
        yield 'full name' => ['error:dump'];
        yield 'abbreviated' => ['err:dum'];
    }

    /**
     * "error:dump <path> --force" removes <path> recursively: a stored error:dump (even abbreviated)
     * must never run, wherever the record came from.
     */
    #[DataProvider('errorDumpNameProvider')]
    public function testErrorDumpIsNeverExecuted(string $commandName): void
    {
        $fs = new Filesystem();
        $victim = TestPaths::buildDir().'/error-dump-victim';
        $fs->dumpFile($victim.'/keep.txt', 'keep');

        $command = self::findCommand(1, $this->em);
        $command->setCommand($commandName);
        $command->setArguments(escapeshellarg($victim).' --force');
        $this->em->flush();

        try {
            $this->assertSame(CommandSchedulerExecution::RESULT_ERROR, $this->execute(1));
            $this->assertFileExists($victim.'/keep.txt');
        } finally {
            $fs->remove($victim);
        }
    }

    public function testCommandThatIsNotStoredIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Only stored scheduled commands can be executed.');

        $this->execution->execute(new ScheduledCommand(), 'test');
    }

    /**
     * A log file that cannot be opened must not break the execution.
     */
    public function testUnwritableLogFileFallsBackToNoLog(): void
    {
        $fs = new Filesystem();
        $fs->mkdir($this->logDir().'/directory.log');
        $this->setLogFile(1, 'directory.log');

        try {
            $this->assertSame(0, $this->execute(1));
            $postEvent = end($this->recorder->events);
            $this->assertInstanceOf(SchedulerCommandPostExecutionEvent::class, $postEvent);
            $this->assertInstanceOf(NullOutput::class, $postEvent->getLog());
        } finally {
            $fs->remove($this->logDir().'/directory.log');
        }
    }
}
