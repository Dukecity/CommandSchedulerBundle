<?php

/** @noinspection PhpMissingFieldTypeInspection */

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Notification\CronMonitorNotification;
use Knp\Bundle\TimeBundle\DateTimeFormatter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
//use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandQueryService;

/**
 * Class MonitorCommand
 * This class is used for monitoring scheduled commands if they run for too long or failed to execute.
 *
 * @author  Daniel Fischer <dfischer000@gmail.com>
 */
#[AsCommand(name: 'scheduler:monitor', description: 'Monitor scheduled commands')]
class MonitorCommand extends Command
{
    /**
     * @param string[] $receiver
     */
    public function __construct(
        private readonly EventDispatcherInterface         $eventDispatcher,
        private readonly DateTimeFormatter                $dateTimeFormatter,
        private readonly int | bool                       $lockTimeout,
        private readonly array                            $receiver,
        private readonly string                           $mailSubject,
        private readonly bool                             $sendMailIfNoError,
        private readonly ScheduledCommandQueryService     $queryService,
    ) {
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this->setDescription('Monitor scheduled commands')
            ->addOption('dump', null, InputOption::VALUE_NONE, 'Display result instead of send mail')
            ->setHelp(<<<'HELP'
The <info>%command.name%</info> is reporting failed and timedout scheduled commands:

  <info>php %command.full_name%</info>

By default the command sends the info via symfony messanger to the configured recipients.
You can just print the infos on the console via the <comment>--dump</comment> option:

  <info>php %command.full_name%</info> <comment>--dump</comment>

HELP);
    }

    /**
     * @throws \Exception
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // If not in dump mode and none receiver is set, exit.
        $dumpMode = (bool) $input->getOption('dump');
        if (!$dumpMode && 0 === count($this->receiver)) {
            $output->writeln('<error>Please add receiver in configuration. Or use --dump option</error>');

            return Command::FAILURE;
        }

        // Fist, get all failed or potential timeout
        $failedCommands = $this->queryService->findFailedAndTimeoutCommands($this->lockTimeout);

        // Commands in error
        if (count($failedCommands) > 0) {
            // if --dump option, don't send mail
            if ($dumpMode) {
                $this->writeSubject($output);
                $this->dump($output, $failedCommands);
            } else {
                $this->eventDispatcher->dispatch(new SchedulerCommandFailedEvent($failedCommands));
            }

            return Command::SUCCESS;
        }

        if ($dumpMode) {
            $output->writeln('<info>No errors found.</info>');

            if ($this->sendMailIfNoError) {
                $this->writeSubject($output);
            }
        } elseif ($this->sendMailIfNoError) {
            // option "send_ok": report that everything is fine
            $this->eventDispatcher->dispatch(new SchedulerCommandMonitorOkEvent());
        }

        return Command::SUCCESS;
    }

    /**
     * Show the subject of the mail that would be sent (option "monitor_mail_subject").
     */
    private function writeSubject(OutputInterface $output): void
    {
        $output->writeln(sprintf('Mail subject: <comment>%s</comment>', CronMonitorNotification::formatSubject($this->mailSubject)));
    }

    /**
     * Print a table of locked Commands to console.
     *
     * @param ScheduledCommandInterface[] $failedCommands
     * @throws \Exception
     */
    private function dump(OutputInterface $output, array $failedCommands): void
    {
        $table = new Table($output);
        $table->setStyle('box');
        $table->setHeaders(['Name', 'LastReturnCode', 'Locked', 'LastExecution', 'NextExecution']);

        foreach ($failedCommands as $command) {
            $lockedInfo = match ($command->getLocked()) {
                true => '<error>LOCKED</error>',
            default => ''
            };

            $lastReturnInfo = match ($command->getLastReturnCode()) {
                null => '',
                0 => '<info>0 (success)</info>',
                // no break
            default => '<error>'.$command->getLastReturnCode().' (error)</error>'
            };


            $lastRunDate = $command->getLastExecution();
            if($lastRunDate)
            {
                $lastRunDateText = $lastRunDate->format('Y-m-d H:i').' ('
                    .$this->dateTimeFormatter->formatDiff($command->getLastExecution()).')';
            }
            else {
                $lastRunDateText = '';
            }

            $nextRunDate = $command->getNextRunDate();
            if($nextRunDate)
            {
                $nextRunDateText = $nextRunDate->format('Y-m-d H:i').' ('
                 .$this->dateTimeFormatter->formatDiff($command->getLastExecution()).')';
            }
            else {
                $nextRunDateText = '';
            }

            $table->addRow([
                $command->getName(),
                $lastReturnInfo,
                $lockedInfo,
                $lastRunDateText,
                $nextRunDateText
            ]);
        }

        $table->render();
    }
}
