<?php

/** @noinspection PhpUnused */
/** @noinspection PhpMissingFieldTypeInspection */

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\DueCommands;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Class ExecuteCommand : This class is the entry point to execute all scheduled command.
 *
 * @author  Julien Guyon <julienguyon@hotmail.com>
 */
#[AsCommand(name: 'scheduler:execute', description: 'Execute scheduled commands')]
class ExecuteCommand extends Command
{
    use LockableTrait;

    public function __construct(
        private readonly CommandSchedulerExecution $commandSchedulerExecution,
        private readonly DueCommands $dueCommands,
        private readonly string $environment,
        private readonly string $cacheDir,
    ) {
        parent::__construct();
    }

    /**
     * The name of the process lock. By default Symfony locks the command name for the whole host: applications on the
     * same server would block each other. The cache directory differs per application and environment.
     *
     * @internal
     */
    public static function lockName(string $cacheDir): string
    {
        return 'scheduler:execute-'.hash('xxh128', $cacheDir);
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this->setDescription('Execute scheduled commands')
            ->addOption('dump', null, InputOption::VALUE_NONE, 'Display next execution')
            ->addOption('no-output', null, InputOption::VALUE_NONE, 'Disable output message from scheduler')
            ->setHelp(<<<'HELP'
The <info>%command.name%</info> is the entry point to execute all scheduled command:

You can list the commands with last and next execution time with
<info>php bin/console scheduler:list</info>

The exit code is 1 if a scheduled command failed, was not allowed or not found
(a command skipped because it is locked by another process or no longer due is no failure).

HELP
            );
    }

    /**
     * @throws ExceptionInterface
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // the verbosity of the scheduled commands (their log files), before --no-output silences the scheduler
        $commandsVerbosity = $output->getVerbosity();

        if (true === $input->getOption('no-output')) {
            $output->setVerbosity(OutputInterface::VERBOSITY_QUIET);
        }

        /*
         * Be sure that there are no overlapping Execution of commands of this application on this host. Schedulers on
         * other hosts are kept apart by the lock of every scheduled command, see ScheduledCommandLocker.
         * @see https://symfony.com/doc/current/console/lockable_trait.html
         */
        if (!$this->lock(self::lockName($this->cacheDir))) {
            $output->writeln('The command is already running in another process.');

            return Command::SUCCESS;
        }

        try {
            $allSucceeded = $this->executeDueCommands($input, $output, (bool) $input->getOption('dump'), $commandsVerbosity);
        } finally {
            $this->release();
        }

        // cron / systemd / CI can detect failed scheduled commands (a command locked by another process is no failure)
        return $allSucceeded ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return bool false if a command failed, was not allowed or not found
     */
    private function executeDueCommands(InputInterface $input, OutputInterface $output, bool $dumpMode, int $commandsVerbosity): bool
    {
        // a real console: the listing and the progress bar get their own sections, so the bar can be cleared
        if ($output instanceof ConsoleOutputInterface) {
            $io = new SymfonyStyle($input, $output->section());
            $progressOutput = $output->section();
        } else {
            $io = new SymfonyStyle($input, $output);
            $progressOutput = $output;
        }

        $commandsToExecute = $this->dueCommands->find();
        $amountCommands = count($commandsToExecute);

        $io->title('Start : '.($dumpMode ? 'Dump' : 'Execute').' of '.$amountCommands.' scheduled command(s)');

        if (0 === $amountCommands) {
            $io->success('Nothing to do.');

            return true;
        }

        if ($dumpMode) {
            foreach ($commandsToExecute as $command) {
                $io->info($command->getName().': '.$command->getCommand().' '.$command->getArguments());
            }

            return true;
        }

        $progress = new ProgressBar($progressOutput);
        $progress->setMessage('Start');
        $progress->start($amountCommands);
        $allSucceeded = true;

        foreach ($commandsToExecute as $command) {
            $label = $command->getCommand().' '.$command->getArguments();
            $progress->setMessage('Start Execution of '.$label);
            $io->comment('Start Execution of '.$label);

            // the scheduled commands run in the environment of the scheduler (bin/console --env=...)
            // onlyIfDue: the command may have been disabled or run by another scheduler while the previous ones ran
            $result = $this->commandSchedulerExecution->execute($command, $this->environment, $commandsVerbosity, onlyIfDue: true);

            match ($result->status) {
                ExecutionStatus::Succeeded => $io->success($command->getName().': '.$label),
                ExecutionStatus::Locked => $io->warning($command->getName().': SKIPPED (locked by another process): '.$label),
                ExecutionStatus::Skipped => $io->note($command->getName().': SKIPPED (no longer due: disabled, rescheduled or run by another scheduler): '.$label),
                ExecutionStatus::NotAllowed => $io->error($command->getName().': NOT ALLOWED (excluded/included commands configuration): '.$label),
                ExecutionStatus::CommandNotFound => $io->error($command->getName().': COMMAND NOT FOUND: '.$label),
                ExecutionStatus::Failed, ExecutionStatus::Error => $io->error($command->getName().': ERROR '.$result->getReturnCode().': '.$label),
            };

            if (!in_array($result->status, [ExecutionStatus::Succeeded, ExecutionStatus::Locked, ExecutionStatus::Skipped], true)) {
                $allSucceeded = false;
            }

            $progress->advance();
        }

        $progress->finish();

        if ($progressOutput instanceof ConsoleSectionOutput) {
            $progressOutput->clear();
        }

        $io->section('Finished Executions');

        return $allSucceeded;
    }
}
