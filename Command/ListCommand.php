<?php

/** @noinspection PhpMissingFieldTypeInspection */

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Knp\Bundle\TimeBundle\DateTimeFormatter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class ListCommand
 * This class is for listing all commands.
 */
#[AsCommand(name: 'scheduler:list', description: 'List scheduled commands')]
class ListCommand extends Command
{
    public function __construct(
        private readonly ScheduledCommandStore $store,
        private readonly DateTimeFormatter $dateTimeFormatter,
    ) {
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this->setDescription('List scheduled commands')
            ->setHelp('This class is for listing all active commands.');
    }

    /**
     * @throws \Exception
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $commands = $this->store->findAll();

        $table = new Table($output);
        $table->setStyle('box');
        $table->setHeaders(['Name', 'Command', 'Arguments', 'Tags', 'Locked', 'LastExecution', 'NextExecution']);

        foreach ($commands as $command) {
            $lockedInfo = match ($command->isLocked()) {
                true => '<error>LOCKED</error>',
                default => '<info>NO</info>',
            };

            $lastReturnName = match ($command->getLastReturnCode()) {
                null, 0 => '<info>'.$command->getName().'</info>',
                default => '<error>'.$command->getName().'</error>',
            };

            if (!CronSchedule::isValid($command->getCronExpression())) {
                $nextRunDateText = '<error>invalid schedule</error>';
            } elseif ($nextRunDate = $command->getNextRunDate()) {
                $nextRunDateText = $this->dateTimeFormatter->formatDiff($nextRunDate);
            } else {
                $nextRunDateText = '';
            }

            if ($lastRunDate = $command->getLastExecution()) {
                $lastRunDateText = $this->dateTimeFormatter->formatDiff($lastRunDate);
            } else {
                $lastRunDateText = '';
            }

            $table->addRow([
                $lastReturnName,
                $command->getCommand(),
                $command->getArguments(),
                implode(', ', $command->getTags()),
                $lockedInfo,
                $lastRunDateText,
                $nextRunDateText,
                // $command->getNextRunDateForHumans(),
            ]);
        }

        $table->render();

        return Command::SUCCESS;
    }
}
