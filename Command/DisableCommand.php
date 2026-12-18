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
 * Command to disable one or all scheduled commands.
 */
#[AsCommand(name: 'scheduler:disable', description: 'Command to disable one or all scheduled commands')]
class DisableCommand extends Command
{
    use InputValueTrait;

    private SymfonyStyle $io;

    private bool $disableAll;
    private ?string $scheduledCommandName = null;

    public function __construct(
        private readonly ScheduledCommandStore $store,
    ) {
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::OPTIONAL, 'Name of the command to disable')
            ->addOption('all', 'A', InputOption::VALUE_NONE, 'Disable all scheduled commands')
        ;
    }

    /**
     * Initialize parameters and services used in execute function.
     */
    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        $this->disableAll = (bool) $input->getOption('all');
        $this->scheduledCommandName = self::toString($input->getArgument('name'));

        $this->io = new SymfonyStyle($input, $output);
    }

    /**
     * @throws \Exception
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->disableAll && empty($this->scheduledCommandName)) {
            $this->io->error('Either the name of a scheduled command or the --all option must be set.');

            return Command::FAILURE;
        }

        // disable ALL
        if ($this->disableAll) {
            // disable all commands
            foreach ($this->store->findAll() as $command) {
                // @see https://github.com/Dukecity/CommandSchedulerBundle/issues/46
                if ($command->getCommand() !== $this->getName()) {
                    $this->disable($command);
                }
            }
        } else {
            // disable one
            $scheduledCommand = $this->store->findByName((string) $this->scheduledCommandName);

            if (null === $scheduledCommand) {
                $this->io->error(
                    sprintf(
                        'Scheduled Command with name "%s" not found.',
                        $this->scheduledCommandName
                    )
                );

                return Command::FAILURE;
            }

            // only if it is not already disabled
            if (!$scheduledCommand->isDisabled()) {
                $this->disable($scheduledCommand);
            }
        }

        $this->store->flush();

        return Command::SUCCESS;
    }

    /**
     * @throws \Exception
     */
    protected function disable(ScheduledCommandInterface $command): void
    {
        $command->setDisabled(true);

        $this->io->success(sprintf('Scheduled Command "%s" has been disabled.', $command->getName()));
    }
}
