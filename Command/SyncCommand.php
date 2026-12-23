<?php

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Sync\ScheduledCommandSynchronizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates and updates the scheduled commands defined in code (#[AsScheduledCommand], option "scheduled_commands").
 */
#[AsCommand(name: 'scheduler:sync', description: 'Create and update the scheduled commands defined in code')]
class SyncCommand extends Command
{
    public function __construct(
        private readonly ScheduledCommandSynchronizer $synchronizer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would change')
            ->addOption('prune', null, InputOption::VALUE_NONE, 'Remove the commands whose definition is gone, instead of disabling them')
            ->setHelp(<<<'HELP'
The <info>%command.name%</info> command creates the scheduled commands defined with <comment>#[AsScheduledCommand]</comment>
or the option <comment>scheduled_commands</comment>, and writes changed definitions into the stored ones (run it on
every deployment, after the migrations):

  <info>php %command.full_name%</info>

A command whose definition was removed is disabled (<comment>--prune</comment>: removed). Their state (enabled,
last execution, lock) and the fields of the GUI that are not part of the definition (ping back URLs, notes)
are kept. Commands created in the GUI or with scheduler:add are not touched, except one with the name of a
definition: the code takes it over.

The exit code is 1 if a definition is invalid.
HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $report = $this->synchronizer->sync($dryRun, (bool) $input->getOption('prune'));

        $rows = [];
        foreach ($report->created as $name) {
            $rows[] = [$name, 'created', ''];
        }
        foreach ($report->updated as $name => $fields) {
            $rows[] = [$name, 'updated', implode(', ', $fields)];
        }
        foreach ($report->disabled as $name) {
            $rows[] = [$name, 'disabled', 'no longer defined'];
        }
        foreach ($report->removed as $name) {
            $rows[] = [$name, 'removed', 'no longer defined'];
        }
        foreach ($report->errors as $name => $messages) {
            $rows[] = [$name, 'invalid', implode("\n", $messages)];
        }

        if ([] !== $rows) {
            $io->table(['Name', $dryRun ? 'Would be' : 'Result', 'Details'], $rows);
        }

        $summary = sprintf('%d defined in code, %d unchanged.', count($this->synchronizer->getDefinitions()), count($report->unchanged));

        if ([] !== $report->errors) {
            $io->error('Invalid definitions were not stored. '.$summary);

            return Command::FAILURE;
        }

        $io->success(($dryRun && $report->hasChanges() ? 'Dry run, nothing was changed. ' : '').$summary);

        return Command::SUCCESS;
    }
}
