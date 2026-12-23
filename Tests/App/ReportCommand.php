<?php

namespace App\Tests\App;

use Dukecity\CommandSchedulerBundle\Attribute\AsScheduledCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A console command scheduled in code (scheduler:sync tests): twice, with other arguments.
 */
#[AsCommand(name: 'app:report', description: 'Writes a report')]
#[AsScheduledCommand(cron: '0 6 * * *', arguments: '--period=daily', tags: ['reports'], timeout: 600)]
#[AsScheduledCommand(cron: '0 7 * * 1', name: 'weekly-report', arguments: '--period=weekly', priority: 5, catchUp: false, enabled: false, retries: 2, retryDelay: 600)]
class ReportCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('period', null, InputOption::VALUE_REQUIRED, 'daily or weekly', 'daily');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('report');

        return Command::SUCCESS;
    }
}
