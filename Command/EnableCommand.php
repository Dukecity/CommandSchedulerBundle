<?php

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Enable one or all scheduled commands, the counterpart of scheduler:disable (e.g. after "scheduler:disable --all"
 * during an incident).
 */
#[AsCommand(name: 'scheduler:enable', description: 'Enable one or all scheduled commands')]
class EnableCommand extends Command
{
    use InputValueTrait;

    public function __construct(
        private readonly ScheduledCommandStore $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::OPTIONAL, 'Name of the command to enable')
            ->addOption('all', 'A', InputOption::VALUE_NONE, 'Enable all scheduled commands')
            ->setHelp(<<<'HELP'
                Enable a disabled scheduled command, or all of them with <info>--all</info>:

                  <info>php %command.full_name% my-command</info>
                  <info>php %command.full_name% --all</info>

                A command with "execute immediately" runs on the next scheduler run, the others on their schedule.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $all = (bool) $input->getOption('all');
        $name = self::toString($input->getArgument('name'));

        if (!$all && '' === $name) {
            $io->error('Either the name of a scheduled command or the --all option must be set.');

            return Command::FAILURE;
        }

        if ($all) {
            $commands = array_values(array_filter(
                $this->store->findAll(),
                static fn (ScheduledCommandInterface $command): bool => $command->isDisabled()
            ));
        } else {
            $command = $this->store->findByName($name);

            if (null === $command) {
                $io->error(sprintf('Scheduled Command with name "%s" not found.', $name));

                return Command::FAILURE;
            }

            $commands = [$command];
        }

        foreach ($commands as $command) {
            if (!$command->isDisabled()) {
                $io->note(sprintf('Scheduled Command "%s" is already enabled.', $command->getName()));
                continue;
            }

            $command->setDisabled(false);
            $io->success(sprintf('Scheduled Command "%s" has been enabled.', $command->getName()));

            if (!CronSchedule::isValid($command->getCronExpression())) {
                $io->warning(sprintf('Scheduled Command "%s" has an invalid schedule ("%s"): it will not run until it is fixed.', $command->getName(), $command->getCronExpression()));
            }
        }

        $this->store->flush();

        return Command::SUCCESS;
    }
}
