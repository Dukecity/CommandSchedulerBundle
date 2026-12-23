<?php

/** @noinspection PhpMissingFieldTypeInspection */

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Notification\CronMonitorNotification;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Service\MonitorReason;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Knp\Bundle\TimeBundle\DateTimeFormatter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
// use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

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
        private readonly SchedulerMonitor $monitor,
        private readonly DateTimeFormatter $dateTimeFormatter,
        private readonly array $receiver,
        private readonly string $mailSubject,
        private readonly bool $sendMailIfNoError,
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

        // failed commands and commands locked longer than "lock_timeout"
        $report = $this->monitor->check();

        if (!$dumpMode) {
            // option "send_ok": also report that everything is fine
            $this->monitor->notify($report, $this->sendMailIfNoError);

            return Command::SUCCESS;
        }

        // --dump: show what would be sent instead of sending it
        if ($report->isHealthy()) {
            $output->writeln('<info>No errors found.</info>');

            if ($this->sendMailIfNoError) {
                $this->writeSubject($output);
            }
        } else {
            $this->writeSubject($output);
            $this->dump($output, $report->failedCommands);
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
     *
     * @throws \Exception
     */
    private function dump(OutputInterface $output, array $failedCommands): void
    {
        $table = new Table($output);
        $table->setStyle('box');
        $table->setHeaders(['Name', 'Reason', 'LastReturnCode', 'Locked', 'LastExecution', 'NextExecution']);

        foreach ($failedCommands as $command) {
            $lockedInfo = match ($command->isLocked()) {
                true => '<error>LOCKED</error>',
                default => '',
            };

            $lastReturnInfo = match ($command->getLastReturnCode()) {
                null => '',
                0 => '<info>0 (success)</info>',
                // no break
                default => '<error>'.$command->getLastReturnCode().' (error)</error>',
            };

            $lastRunDate = $command->getLastExecution();
            if ($lastRunDate) {
                $lastRunDateText = $lastRunDate->format('Y-m-d H:i').' ('
                    .$this->dateTimeFormatter->formatDiff($lastRunDate).')';
            } else {
                $lastRunDateText = '';
            }

            $nextRunDate = $command->getNextRunDate();
            if (!CronSchedule::isValid($command->getCronExpression())) {
                $nextRunDateText = '<error>invalid schedule</error>';
            } elseif ($nextRunDate) {
                $nextRunDateText = $nextRunDate->format('Y-m-d H:i').' ('
                 .$this->dateTimeFormatter->formatDiff($nextRunDate).')';
            } else {
                $nextRunDateText = '';
            }

            $table->addRow([
                $command->getName(),
                '<error>'.MonitorReason::of($command)->label().'</error>',
                $lastReturnInfo,
                $lockedInfo,
                $lastRunDateText,
                $nextRunDateText,
            ]);
        }

        $table->render();
    }
}
