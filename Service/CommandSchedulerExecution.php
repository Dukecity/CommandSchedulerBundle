<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;

use function Symfony\Component\String\u;

class CommandSchedulerExecution
{
    /** Return code when the command could not be found, its arguments are invalid or it threw an exception. */
    public const int RESULT_ERROR = -1;

    /** Return code when the command was skipped because it is locked (e.g. running in another process). */
    public const int RESULT_LOCKED = -2;

    private string $logPath;
    private EntityManagerInterface $em;
    private Application $application;
    private LoggerInterface $logger;

    /**
     * @param class-string<ScheduledCommandInterface> $scheduledCommandClass
     */
    public function __construct(
        KernelInterface $kernel,
        ParameterBagInterface $parameterBag,
        ?LoggerInterface $logger,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ManagerRegistry $managerRegistry,
        private readonly string $managerName,
        private readonly string $scheduledCommandClass,
        private readonly ?CommandParser $commandParser = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->em = $this->getEntityManager();
        $logPath = $parameterBag->get('dukecity_command_scheduler.log_path');
        if (!is_string($logPath)) {
            throw new \InvalidArgumentException('The parameter "dukecity_command_scheduler.log_path" must be a string.');
        }
        $this->logPath = u($logPath)->ensureEnd(DIRECTORY_SEPARATOR)->toString();

        $this->application = new Application($kernel);
        $this->application->setAutoExit(false);
    }

    /**
     * Execute a scheduled command, unless it is locked by another process.
     *
     * @return int the return code of the command, RESULT_ERROR or RESULT_LOCKED
     */
    public function executeCommand(
        ScheduledCommandInterface $scheduledCommand,
        string $env,
        int $commandsVerbosity = OutputInterface::VERBOSITY_NORMAL): int
    {
        $id = $scheduledCommand->getId();

        if (!$this->lockCommand($scheduledCommand)) {
            // Locked by another process: don't run it and don't touch its state (the lock belongs to the other process)
            $this->logger->warning('ScheduledCommand skipped, it is locked', ['name' => $scheduledCommand->getName()]);

            return self::RESULT_LOCKED;
        }

        /** @var ScheduledCommandInterface $scheduledCommand */
        $scheduledCommand = $this->em->find($this->scheduledCommandClass, $id);

        $result = $this->doExecution($scheduledCommand, $env, $commandsVerbosity);

        // A failing command (e.g. a database error) can close the entity manager: get a fresh one
        if (!$this->em->isOpen()) {
            $this->logger->notice('Entity manager closed by the scheduled command, resetting it', ['name' => $scheduledCommand->getName()]);
            $this->managerRegistry->resetManager($this->managerName);
            $this->em = $this->getEntityManager();
        }

        // Reactivate the command in DB
        /** @var ScheduledCommandInterface $scheduledCommand */
        $scheduledCommand = $this->em->find($this->scheduledCommandClass, $id);

        $scheduledCommand->setLastReturnCode($result);
        $scheduledCommand->setLocked(false);
        $scheduledCommand->setExecuteImmediately(false);
        $this->em->flush();

        /*
         * This clear() is necessary to avoid conflict between commands and to be sure that none entity are managed
         * before entering in a new command
         */
        $this->em->clear();
        gc_collect_cycles();

        return $result;
    }

    private function getEntityManager(): EntityManagerInterface
    {
        $em = $this->managerRegistry->getManager($this->managerName);

        if (!$em instanceof EntityManagerInterface) {
            throw new \LogicException(sprintf('The manager "%s" must be a Doctrine ORM entity manager.', $this->managerName));
        }

        return $em;
    }

    /**
     * Lock the command in the database (SELECT ... FOR UPDATE) to avoid parallel execution.
     *
     * @return bool false if the command is already locked by another process
     */
    private function lockCommand(ScheduledCommandInterface $scheduledCommand): bool
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            // reload the command from the database, it could have been locked in the meantime
            // http://dev.mysql.com/doc/refman/5.7/en/innodb-locking-reads.html
            $notLockedCommand = $this->findNotLockedCommandForUpdate($scheduledCommand);

            if (null === $notLockedCommand) {
                $connection->rollBack();

                return false;
            }

            $notLockedCommand->setLastExecution(new \DateTimeImmutable());
            $notLockedCommand->setLocked(true);
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->logger->error('ScheduledCommand could not be locked', [
                'name' => $scheduledCommand->getName(),
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Same as ScheduledCommandQueryService::getNotLockedCommand(), but always on $this->em:
     * the entity manager may have been reset after a failed command, and the row lock must be taken
     * in the transaction of the entity manager that flushes the lock.
     */
    private function findNotLockedCommandForUpdate(ScheduledCommandInterface $scheduledCommand): ?ScheduledCommandInterface
    {
        $command = $this->em->createQueryBuilder()
            ->select('command')
            ->from($this->scheduledCommandClass, 'command')
            ->where('command.locked = false')
            ->andWhere('command.id = :id')
            ->setParameter('id', $scheduledCommand->getId())
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $command instanceof ScheduledCommandInterface ? $command : null;
    }

    /**
     * Run the command. Every failure (unknown command, invalid arguments, exception) results in RESULT_ERROR.
     */
    private function doExecution(ScheduledCommandInterface $scheduledCommand, string $env, int $commandsVerbosity): int
    {
        $logOutput = $this->getLog($scheduledCommand, $commandsVerbosity);

        $startRun = new \DateTimeImmutable();
        $exception = null;
        $result = self::RESULT_ERROR;

        try {
            $this->eventDispatcher->dispatch(new SchedulerCommandPreExecutionEvent($scheduledCommand));

            $command = $this->application->find((string) $scheduledCommand->getCommand());
            $this->assertCommandAllowed($scheduledCommand, $command);
            $input = $this->getInputCommand($scheduledCommand, $command, $env);

            $command->ignoreValidationErrors();
            $result = $command->run($input, $logOutput);

            $this->em->clear();
        } catch (\Throwable $e) {
            $exception = $e;
            $result = self::RESULT_ERROR;

            $logOutput->writeln($e->getMessage());
            $logOutput->writeln($e->getTraceAsString());

            $this->logger->error('ScheduledCommand failed', [
                'name' => $scheduledCommand->getName(),
                'command' => $scheduledCommand->getCommand(),
                'message' => $e->getMessage(),
                'commandNotFound' => $e instanceof CommandNotFoundException,
            ]);
        } finally {
            $endRun = new \DateTimeImmutable();

            $profiling = [
                'startRun' => $startRun,
                'endRun' => $endRun,
                'runtime' => $startRun->diff($endRun),
            ];

            $this->eventDispatcher->dispatch(new SchedulerCommandPostExecutionEvent($scheduledCommand, $result, $logOutput, $profiling, $exception));
        }

        return $result;
    }

    /**
     * Excluded commands / namespaces must not run, even if they got into the database without the GUI
     * (CLI, custom admin, fixtures, SQL) or were excluded after they had been scheduled.
     * The resolved name is checked as well: find() accepts abbreviations ("lint:yam") and aliases.
     *
     * @throws \RuntimeException
     */
    private function assertCommandAllowed(ScheduledCommandInterface $scheduledCommand, Command $command): void
    {
        if (null === $this->commandParser) {
            return;
        }

        $names = array_unique([(string) $scheduledCommand->getCommand(), (string) $command->getName()]);

        foreach ($names as $name) {
            if (!$this->commandParser->isCommandAllowed($name)) {
                throw new \RuntimeException(sprintf('The command "%s" is not allowed by the excluded/included commands configuration.', $name));
            }
        }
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

        if (!is_dir($this->logPath) && !@mkdir($this->logPath, 0775, true) && !is_dir($this->logPath)) {
            $this->logger->warning('ScheduledCommand log directory could not be created', ['directory' => $this->logPath]);

            return new NullOutput();
        }

        $stream = @fopen($file, 'ab');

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
