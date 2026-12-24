<?php

namespace App\Tests\App;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Throws an exception with a password in its message and in the arguments of its trace.
 */
#[AsCommand(name: 'app:fail', description: 'Throws an exception', hidden: true)]
class FailCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->connect('tr4ce-s3cret');
    }

    private function connect(string $password): int
    {
        throw new \RuntimeException(sprintf('No connection to mysql://app:s3cret@db/app (%d characters)', strlen($password)));
    }
}
