<?php

namespace Dukecity\CommandSchedulerBundle\SymfonyScheduler;

use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\DueCommands;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the due scheduled commands, one after the other, like scheduler:execute: with the same locking, execution
 * history, events and ping back.
 *
 * A failed command does not fail the message (Messenger would retry it and run the other commands again): it is
 * logged, recorded like any execution and reported by scheduler:monitor.
 */
final class RunDueCommandsHandler
{
    private LoggerInterface $logger;

    public function __construct(
        private readonly CommandSchedulerExecution $execution,
        private readonly DueCommands $dueCommands,
        private readonly string $environment,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * @return array<string, ExecutionStatus> the status of every executed command, by name
     */
    public function __invoke(RunDueCommandsMessage $message): array
    {
        $statuses = [];

        foreach ($this->dueCommands->find() as $command) {
            // onlyIfDue: the command may have been disabled or run by another scheduler while the previous ones ran
            $result = $this->execution->execute($command, $this->environment, OutputInterface::VERBOSITY_NORMAL, onlyIfDue: true);
            $statuses[$command->getName()] = $result->status;

            $context = ['name' => $command->getName(), 'status' => $result->status->name, 'returnCode' => $result->getReturnCode()];
            match ($result->status) {
                ExecutionStatus::Succeeded, ExecutionStatus::Locked, ExecutionStatus::Skipped => $this->logger->info('Scheduled command executed by the Symfony Scheduler', $context),
                default => $this->logger->error('Scheduled command failed in the Symfony Scheduler', $context),
            };
        }

        return $statuses;
    }
}
