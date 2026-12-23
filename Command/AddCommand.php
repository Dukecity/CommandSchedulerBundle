<?php

/** @noinspection PhpMissingFieldTypeInspection */

namespace Dukecity\CommandSchedulerBundle\Command;

use Dukecity\CommandSchedulerBundle\Exception\InvalidScheduledCommandException;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Add a command.
 *
 * @example php bin/console scheduler:add 'myCommand' 'debug:router' '' '@daily' 10, 'mycommand.log' false, false
 */
#[AsCommand(name: 'scheduler:add', description: 'Add a scheduled command')]
class AddCommand extends Command
{
    use InputValueTrait;

    public function __construct(
        private readonly ScheduledCommandManager $scheduledCommandManager,
        private readonly ScheduledCommandFactory $scheduledCommandFactory,
    ) {
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this->setDescription('Add a scheduled command')
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the command')
            ->addArgument('cmd', InputArgument::REQUIRED, 'command')
            ->addArgument('arguments', InputArgument::REQUIRED, 'arguments')
            ->addArgument('cronExpression', InputArgument::REQUIRED, 'cronExpression')
            ->addArgument('logFile', InputArgument::OPTIONAL, 'logFile')
            ->addArgument('priority', InputArgument::OPTIONAL, 'priority', 0)
            ->addArgument('executeImmediately', InputArgument::OPTIONAL, 'executeImmediately', false)
            ->addArgument('disabled', InputArgument::OPTIONAL, 'disabled', false)
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Seconds after which the command counts as timed out (process stopped with "process_isolation", reported by the monitor)')
            ->addOption('retries', null, InputOption::VALUE_REQUIRED, 'Retries of a failed run (0-100)', '0')
            ->addOption('retry-delay', null, InputOption::VALUE_REQUIRED, 'Seconds between a failed run and its retry', '60')
            ->addOption('no-catch-up', null, InputOption::VALUE_NONE, 'Skip runs missed while the scheduler was down or the command was still running, instead of running once as soon as possible')
            // updating: define the command in code (#[AsScheduledCommand], scheduler:sync) or edit it in the GUI
        ;
    }

    /**
     * @throws \Exception
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $commandName = self::toString($input->getArgument('name'));
        $command = self::toString($input->getArgument('cmd'));
        $arguments = self::toString($input->getArgument('arguments'));
        $cronExpression = self::toString($input->getArgument('cronExpression'));
        $priority = self::toInt($input->getArgument('priority'));
        $logFile = self::toString($input->getArgument('logFile'));
        $executeImmediately = (bool) $input->getArgument('executeImmediately');
        $disabled = (bool) $input->getArgument('disabled');
        $timeout = $input->getOption('timeout');

        $cmd = $this->scheduledCommandFactory->create();
        $cmd->setName($commandName)
            ->setCommand($command)
            ->setArguments($arguments)
            ->setCronExpression($cronExpression)
            ->setPriority($priority)
            ->setLogFile($logFile)
            ->setExecuteImmediately($executeImmediately)
            ->setDisabled($disabled)
            // validated by the entity (positive); a non-numeric value is rejected the same way
            ->setTimeout(null === $timeout ? null : (is_numeric($timeout) ? (int) $timeout : -1))
            ->setCatchUp(!$input->getOption('no-catch-up'))
            ->setRetries(self::integerOption($input, 'retries'))
            ->setRetryDelay(self::integerOption($input, 'retry-delay'));

        try {
            // validates like the GUI: cron expression, allowed command, log file name, unique name, ...
            $this->scheduledCommandManager->create($cmd);
        } catch (InvalidScheduledCommandException $e) {
            $messages = [];
            foreach ($e->getViolations() as $violation) {
                $messages[] = $violation->getPropertyPath().': '.$violation->getMessage();
            }

            $io->error(array_merge([sprintf('Could not add the command %s', $commandName)], $messages));

            return Command::FAILURE;
        }

        $io->success(sprintf('The Command %s is added successfully', $commandName));

        return Command::SUCCESS;
    }

    /**
     * An integer option; anything else becomes -1, rejected by the validation of the entity.
     */
    private static function integerOption(InputInterface $input, string $name): int
    {
        $value = $input->getOption($name);

        return is_string($value) && 1 === preg_match('/^\d+$/', $value) ? (int) $value : -1;
    }
}
