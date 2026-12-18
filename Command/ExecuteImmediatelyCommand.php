<?php

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Command to force one, multiple or all scheduled commands to run on the next scheduler:execute.
 */
#[AsCommand(
    name: 'scheduler:execute-immediately',
    description: 'Force one, multiple or all scheduled commands to run on the next scheduler:execute'
)]
class ExecuteImmediatelyCommand extends Command
{
    use InputValueTrait;

    private SymfonyStyle $io;

    private bool $all;
    /** @var string[] */
    private array $scheduledCommandNames = [];

    public function __construct(
        private readonly ScheduledCommandStore $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('names', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Name(s) of the scheduled command(s) to execute immediately')
            ->addOption('all', 'A', InputOption::VALUE_NONE, 'Execute all enabled scheduled commands immediately')
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command flags scheduled commands to be executed
                on the next <info>scheduler:execute</info> run, regardless of their cron expression.

                  <info>php %command.full_name% CommandOne CommandTwo</info>
                  <info>php %command.full_name% --all</info>

                Disabled commands are skipped, because the scheduler never executes them.
                HELP);
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        $this->all = (bool) $input->getOption('all');
        $this->scheduledCommandNames = array_values(array_unique(array_filter(
            array_map(self::toString(...), (array) $input->getArgument('names')),
            static fn (string $name): bool => '' !== $name
        )));

        $this->io = new SymfonyStyle($input, $output);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->all && [] === $this->scheduledCommandNames) {
            $this->io->error('Either the name of at least one scheduled command or the --all option must be set.');

            return Command::FAILURE;
        }

        if ($this->all) {
            foreach ($this->store->findAll(includeDisabled: false) as $command) {
                // @see https://github.com/Dukecity/CommandSchedulerBundle/issues/46
                if ($command->getCommand() !== $this->getName()) {
                    $this->flag($command);
                }
            }

            $this->store->flush();

            return Command::SUCCESS;
        }

        // resolve all names first, so nothing is changed if one of them is unknown
        $commands = [];
        $notFound = [];
        foreach ($this->scheduledCommandNames as $name) {
            $command = $this->store->findByName($name);

            if (null === $command) {
                $notFound[] = $name;
                continue;
            }

            $commands[] = $command;
        }

        if ([] !== $notFound) {
            $this->io->error(sprintf('Scheduled Command(s) not found: "%s".', implode('", "', $notFound)));

            return Command::FAILURE;
        }

        foreach ($commands as $command) {
            if ($command->isDisabled()) {
                $this->io->warning(sprintf('Skipping: Scheduled Command "%s" is disabled.', $command->getName()));
                continue;
            }

            $this->flag($command);
        }

        $this->store->flush();

        return Command::SUCCESS;
    }

    private function flag(ScheduledCommandInterface $command): void
    {
        $command->setExecuteImmediately(true);

        $this->io->success(sprintf('Scheduled Command "%s" will be executed on the next scheduler run.', $command->getName()));
    }
}
