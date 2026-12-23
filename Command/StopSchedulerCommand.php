<?php

/** @noinspection ALL */

/** @noinspection PhpComposerExtensionStubsInspection */

namespace Dukecity\CommandSchedulerBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Code originally taken from https://github.com/Cron/Symfony-Bundle/blob/2.1.0/Command/CronStopCommand.php
 * License: MIT (according to https://github.com/Cron/Symfony-Bundle/blob/2.1.0/LICENSE)
 * Original author: Alexander Lokhman <alex.lokhman@gmail.com>.
 *
 * Adaption to CommandSchedulerBundle by Christoph Singer <singer@webagentur72.de>
 */
#[AsCommand(name: 'scheduler:stop', description: 'Stops command scheduler')]
class StopSchedulerCommand extends Command
{
    use SchedulerPidFileTrait;

    public function __construct(private readonly string $pidFile)
    {
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
The <info>%command.name%</info> stopps the manual scheduler which was startet via <comment>scheduler:start</comment>

HELP
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pidFile = $this->pidFile;
        if (!file_exists($pidFile) && !is_link($pidFile)) {
            $output->writeln(sprintf('<info>%s</info>', 'Command scheduler is not running'));

            return Command::SUCCESS;
        }
        if (!extension_loaded('pcntl')) {
            throw new \RuntimeException('This command needs the pcntl extension to run.');
        }
        // throws for symlinks / files of other users: never signal a PID somebody else planted
        $pid = $this->readPidFile($pidFile);

        if ($pid <= 0) {
            unlink($pidFile);
            $output->writeln(sprintf('<comment>%s</comment>', 'Invalid PID file removed. Scheduler will be stopped before the next run.'));

            return Command::SUCCESS;
        }

        if (!$this->isPidFileLocked($pidFile)) {
            // crash, kill -9, reboot: the PID may belong to an unrelated process by now, never signal it
            unlink($pidFile);
            $output->writeln(sprintf('<comment>%s</comment>', 'Command scheduler is not running, stale PID file removed.'));

            return Command::SUCCESS;
        }

        if (!posix_kill($pid, SIGINT)) {
            if (!unlink($pidFile)) {
                throw new \RuntimeException('Unable to stop scheduler.');
            }
            $output->writeln(sprintf('<comment>%s</comment>', 'Unable to kill command scheduler process. Scheduler will be stopped before the next run.'));

            return Command::SUCCESS;
        }
        unlink($pidFile);
        $output->writeln(sprintf('<info>%s</info>', 'Command scheduler is stopped.'));

        return Command::SUCCESS;
    }
}
