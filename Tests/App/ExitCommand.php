<?php

namespace App\Tests\App;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Ends its PHP process with exit(): only for the "process_isolation" tests (in process it would end the test run).
 */
#[AsCommand(name: 'app:exit', description: 'Calls exit()', hidden: true)]
class ExitCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('code', InputArgument::OPTIONAL, 'Exit code', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $code = $input->getArgument('code');
        \assert(\is_string($code));
        $output->writeln('exiting with '.$code);

        exit((int) $code);
    }
}
