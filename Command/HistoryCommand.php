<?php

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The latest executions of one or all scheduled commands (option "execution_history").
 */
#[AsCommand(name: 'scheduler:history', description: 'Show the latest executions of scheduled commands')]
class HistoryCommand extends Command
{
    public function __construct(
        private readonly ScheduledCommandStore $store,
        private readonly ?ExecutionHistory $history = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::OPTIONAL, 'Name of the scheduled command, all commands if omitted')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Number of executions', '20')
            ->addOption('output', 'o', InputOption::VALUE_NONE, 'Show the end of the output of each execution (option "execution_history.output_length")')
            ->setHelp('Requires the option "execution_history" of the bundle.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (null === $this->history) {
            $io->error('The execution history is disabled, enable the option "dukecity_command_scheduler.execution_history".');

            return Command::FAILURE;
        }

        $limit = $input->getOption('limit');
        if (!is_string($limit) || !ctype_digit($limit) || 0 === (int) $limit) {
            $io->error('--limit must be a positive number.');

            return Command::INVALID;
        }

        $commandId = null;
        $name = $input->getArgument('name');
        if (is_string($name) && '' !== $name) {
            $scheduledCommand = $this->store->findByName($name);

            if (null === $scheduledCommand || null === $scheduledCommand->getId()) {
                $io->error(sprintf('Scheduled command "%s" not found.', $name));

                return Command::FAILURE;
            }

            $commandId = $scheduledCommand->getId();
        }

        $executions = $this->history->findLatest($commandId, (int) $limit);

        if ([] === $executions) {
            $io->info('No executions recorded.');

            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setStyle('box');
        $table->setHeaders(['Started', 'Name', 'Command', 'Status', 'Return code', 'Duration', 'Host', 'Message']);

        foreach ($executions as $execution) {
            $status = $execution->getStatus()->value;

            $table->addRow([
                $execution->getStartedAt()->format('Y-m-d H:i:s'),
                $execution->getName(),
                $execution->getCommand(),
                $execution->isSuccessful() ? '<info>'.$status.'</info>' : '<error>'.$status.'</error>',
                $execution->getReturnCode(),
                sprintf('%.2f s', $execution->getDuration()),
                $execution->getHostname() ?? '',
                $execution->getMessage() ?? '',
            ]);
        }

        $table->render();

        if (true === $input->getOption('output')) {
            foreach ($executions as $execution) {
                $io->section(sprintf('%s %s', $execution->getStartedAt()->format('Y-m-d H:i:s'), $execution->getName()));
                // raw: the output is not console markup
                $output->writeln($execution->getOutput() ?? '(no output)', OutputInterface::OUTPUT_RAW);
                $io->newLine();
            }
        }

        return Command::SUCCESS;
    }
}
