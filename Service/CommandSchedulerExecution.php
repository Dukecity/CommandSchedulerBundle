<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;

use function Symfony\Component\String\u;

class CommandSchedulerExecution
{
    /** Return code when the command could not be found, is not allowed, its arguments are invalid or it threw an exception. */
    public const int RESULT_ERROR = ExecutionResult::RETURN_CODE_ERROR;

    /** Return code when the command was skipped because it is locked (e.g. running in another process). */
    public const int RESULT_LOCKED = ExecutionResult::RETURN_CODE_LOCKED;

    private string $logPath;
    private ?Application $application = null;
    private LoggerInterface $logger;

    public function __construct(
        private readonly KernelInterface $kernel,
        string $logPath,
        ?LoggerInterface $logger,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ManagerRegistry $managerRegistry,
        private readonly string $managerName,
        private readonly ScheduledCommandStore $store,
        private readonly ScheduledCommandLocker $locker,
        private readonly ?CommandPolicy $commandPolicy = null,
        private readonly ?ProcessCommandRunner $processRunner = null,
        private readonly ?ExecutionHistory $history = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        // option "log_path"; '' disables the log files
        $this->logPath = '' === $logPath ? '' : u($logPath)->ensureEnd(DIRECTORY_SEPARATOR)->toString();
    }

    /**
     * Execute a scheduled command, unless it is locked by another process.
     *
     * @param bool $onlyIfDue run it only if it is still due (enabled, not run by another scheduler meanwhile): for
     *                        commands selected as due earlier, see ScheduledCommandLocker::tryAcquire()
     */
    public function execute(
        ScheduledCommandInterface $scheduledCommand,
        string $env,
        int $commandsVerbosity = OutputInterface::VERBOSITY_NORMAL,
        bool $onlyIfDue = false,
    ): ExecutionResult {
        $id = $scheduledCommand->getId();
        if (null === $id) {
            throw new \InvalidArgumentException('Only stored scheduled commands can be executed.');
        }

        $lockedCommand = $this->locker->tryAcquire($scheduledCommand, $onlyIfDue);

        if (ExecutionStatus::Locked === $lockedCommand) {
            // Locked by another process: don't run it and don't touch its state (the lock belongs to the other process)
            $this->logger->warning('ScheduledCommand skipped, it is locked', ['name' => $scheduledCommand->getName()]);

            return ExecutionResult::locked();
        }

        if (!$lockedCommand instanceof ScheduledCommandInterface) {
            $this->logger->info('ScheduledCommand skipped, it is no longer due', ['name' => $scheduledCommand->getName()]);

            return ExecutionResult::skipped();
        }

        [$result, $profile, $output] = $this->doExecution($lockedCommand, $env, $commandsVerbosity);

        // A failing command (e.g. a database error) can close the entity manager: reset it (in place)
        if (!$this->store->getEntityManager()->isOpen()) {
            $this->logger->notice('Entity manager closed by the scheduled command, resetting it', ['name' => $lockedCommand->getName()]);
            $this->managerRegistry->resetManager($this->managerName);
        }

        // Always detach the entity loaded before the run, also after a failure: release() must load the current row.
        // The command may have been edited meanwhile (GUI, CLI): flushing the stale entity would fail on its
        // #[ORM\Version] (OptimisticLockException) and the command would stay locked.
        $this->store->clear();
        $this->locker->release($id, $result->getReturnCode(), $result->status->isRetryable());

        // after release(): a failing history (e.g. its table is missing) must not leave the command locked
        $this->recordHistory($lockedCommand, $result, $profile, $output);

        /*
         * This clear() is necessary to avoid conflict between commands and to be sure that none entity are managed
         * before entering in a new command
         */
        $this->store->clear();
        gc_collect_cycles();

        return $result;
    }

    /**
     * Whether the commands run in their own process (option "process_isolation").
     */
    public function isProcessIsolated(): bool
    {
        return null !== $this->processRunner;
    }

    /**
     * Option "execution_history": store the execution. Failures are logged, they never stop the scheduler.
     */
    private function recordHistory(ScheduledCommandInterface $scheduledCommand, ExecutionResult $result, ExecutionProfile $profile, ?string $output): void
    {
        if (null === $this->history) {
            return;
        }

        try {
            $this->history->record($scheduledCommand, $result, $profile, $output);
        } catch (\Throwable $e) {
            $this->logger->error('ScheduledCommand execution could not be stored in the execution history', [
                'name' => $scheduledCommand->getName(),
                'message' => $e->getMessage(),
            ]);

            if (!$this->store->getEntityManager()->isOpen()) {
                $this->managerRegistry->resetManager($this->managerName);
            }
        }
    }

    /**
     * Run the command. Every failure (not allowed, unknown command, invalid arguments, exception) is caught.
     *
     * @return array{ExecutionResult, ExecutionProfile, string|null} the result, the profile and the end of the output
     *                                                               (option "execution_history.output_length")
     */
    private function doExecution(ScheduledCommandInterface $scheduledCommand, string $env, int $commandsVerbosity): array
    {
        $logOutput = $this->getLog($scheduledCommand, $commandsVerbosity);

        // the output goes to the log file (if any) and its end into the history
        $outputLength = $this->history?->getOutputLength() ?? 0;
        $tail = $outputLength > 0 ? new TailOutput($logOutput, $outputLength, $commandsVerbosity) : null;
        $output = $tail ?? $logOutput;

        $startRun = new \DateTimeImmutable();

        try {
            $this->eventDispatcher->dispatch(new SchedulerCommandPreExecutionEvent($scheduledCommand));

            $commandName = (string) $scheduledCommand->getCommand();
            // check before find(): an excluded command must be reported as such, even if it doesn't exist
            $this->commandPolicy?->assertCommandAllowed($commandName);
            $command = $this->getApplication()->find($commandName);
            // find() accepts abbreviations ("lint:yam") and aliases: check the resolved name as well
            $this->commandPolicy?->assertCommandAllowed((string) $command->getName());
            $input = $this->getInputCommand($scheduledCommand, $command, $env);

            if (null !== $this->processRunner) {
                // option "process_isolation": the arguments were validated above, the command runs in its own process,
                // stopped after the timeout of the scheduled command (else option "process_timeout")
                $exitCode = $this->processRunner->run((string) $command->getName(), $scheduledCommand->getArguments(), $env, $output, $scheduledCommand->getTimeout());
            } else {
                $command->ignoreValidationErrors();
                $exitCode = $command->run($input, $output);
            }

            $result = ExecutionResult::fromExitCode($exitCode);

            $this->store->clear();
        } catch (\Throwable $e) {
            $result = ExecutionResult::fromThrowable($e);

            // the message can contain credentials (e.g. a DSN)
            $message = SecretRedactor::redact($e->getMessage());

            $output->writeln($message);
            // the trace only into the log file: it would push the end of the output out of the history
            $logOutput->writeln(self::formatTrace($e));

            $this->logger->error('ScheduledCommand failed', [
                'name' => $scheduledCommand->getName(),
                'command' => $scheduledCommand->getCommand(),
                'message' => $message,
                'status' => $result->status->value,
            ]);
        }

        $profile = new ExecutionProfile($startRun, new \DateTimeImmutable());
        $outputTail = $tail?->getTail();

        $this->eventDispatcher->dispatch(new SchedulerCommandPostExecutionEvent(
            $scheduledCommand,
            $result->getReturnCode(),
            $logOutput,
            $profile,
            $result->exception,
            $result,
            $outputTail,
        ));

        return [$result, $profile, $outputTail];
    }

    /**
     * Like Throwable::getTraceAsString(), without the arguments: PHP prints them (e.g. passwords) unless
     * zend.exception_ignore_args is enabled.
     */
    private static function formatTrace(\Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $lines[] = sprintf(
                '#%d %s: %s%s%s()',
                $i,
                isset($frame['file'], $frame['line']) ? $frame['file'].'('.$frame['line'].')' : '[internal function]',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'],
            );
        }

        return implode("\n", $lines);
    }

    /**
     * The console application of the kernel, created on first use (not for every request that builds this service).
     */
    private function getApplication(): Application
    {
        if (null === $this->application) {
            $this->application = new Application($this->kernel);
            $this->application->setAutoExit(false);
        }

        return $this->application;
    }

    /**
     * Log into the configured log file of the command, or nowhere.
     */
    private function getLog(
        ScheduledCommandInterface $scheduledCommand,
        int $commandsVerbosity = OutputInterface::OUTPUT_NORMAL,
    ): OutputInterface {
        if ('' === $this->logPath || empty($scheduledCommand->getLogFile())) {
            return new NullOutput();
        }

        // basename(): never leave the log directory, even for entities not validated by the form
        $file = $this->logPath.u(basename(str_replace('\\', '/', $scheduledCommand->getLogFile())))->ensureEnd('.log');

        // The output can contain sensitive data: new directories and files are not accessible for other users of the
        // host. The umask of the process still applies to the group; existing files keep their permissions.
        $umask = umask();
        umask($umask | 0007);

        try {
            if (!is_dir($this->logPath) && !@mkdir($this->logPath, 0775, true) && !is_dir($this->logPath)) {
                $this->logger->warning('ScheduledCommand log directory could not be created', ['directory' => $this->logPath]);

                return new NullOutput();
            }

            $stream = @fopen($file, 'ab');
        } finally {
            umask($umask);
        }

        if (false === $stream) {
            $this->logger->warning('ScheduledCommand log file could not be opened', ['file' => $file]);

            return new NullOutput();
        }

        return new StreamOutput($stream, $commandsVerbosity);
    }

    /**
     * Build the input of the command: arguments and environment, merged with the application definition.
     * Invalid arguments throw an exception (handled as failed execution).
     */
    private function getInputCommand(ScheduledCommandInterface $scheduledCommand, Command $command, string $env): StringInput
    {
        $inputCommand = new StringInput(
            $scheduledCommand->getCommand().' '.$scheduledCommand->getArguments().' --env='.$env
        );

        $command->mergeApplicationDefinition();
        $inputCommand->bind($command->getDefinition());

        // Disable interactive mode if the current command has no-interaction flag
        if ($inputCommand->hasParameterOption(['--no-interaction', '-n'])) {
            $inputCommand->setInteractive(false);
        }

        return $inputCommand;
    }
}
