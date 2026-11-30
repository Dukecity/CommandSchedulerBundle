<?php

/** @noinspection ALL */

namespace Dukecity\CommandSchedulerBundle\Command;

use Doctrine\Persistence\ObjectManager;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Code originally taken from https://github.com/Cron/Symfony-Bundle/blob/2.1.0/Command/CronStartCommand.php
 * License: MIT (according to https://github.com/Cron/Symfony-Bundle/blob/2.1.0/LICENSE)
 * Original author: Alexander Lokhman <alex.lokhman@gmail.com>.
 *
 * Adaption to CommandSchedulerBundle by Christoph Singer <singer@webagentur72.de>
 */
#[AsCommand(name: 'scheduler:start', description: 'Starts command scheduler')]
class StartSchedulerCommand extends Command
{
    use SchedulerPidFileTrait;

    private ObjectManager $em;

    public function __construct(
        ManagerRegistry $managerRegistry,
        string $managerName,
        private readonly string $pidFile,
    ) {
        $this->em = $managerRegistry->getManager($managerName);

        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this->setDescription('Starts command scheduler')
            ->addOption('blocking', 'b', InputOption::VALUE_NONE, 'Run in blocking mode.')
        ->setHelp(<<<'HELP'
The <info>%command.name%</info> is for running the manual command scheduler:

You can enable the blocking mode with
<info>php %command.full_name%</info> <comment>-b, --blocking</comment>

Deamon (Beta) : If you don't want to set up a cron job, you can use 
<comment>scheduler:start</comment> and <comment>scheduler:stop</comment> commands.
This commands manage a deamon process that will call scheduler:execute every minute. 
It require the pcntlphp extension.
Note that with this mode, if a command with an error, it will stop all the scheduler.

Note : Each command is locked just before his execution (and unlocked after). 
This system avoid to have simultaneous process for the same command. Thus, 
if an non-catchable error occurs, the command won't be executed again unless the problem 
is solved and the task is unlocked manually

HELP
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('blocking')) {
            $output->writeln(sprintf('<info>%s</info>', 'Starting command scheduler in blocking mode. Press CTRL+C to cancel'));
            $this->scheduler($output->isVerbose() ? $output : new NullOutput(), null);

            return Command::SUCCESS;
        }

        if (!extension_loaded('pcntl')) {
            throw new \RuntimeException('This command needs the pcntl extension to run.');
        }

        // create the PID file before forking: the child stops as soon as the file is gone
        $pidHandle = $this->createPidFile();

        if (-1 === $pid = pcntl_fork()) {
            fclose($pidHandle);
            unlink($this->pidFile);

            throw new \RuntimeException('Unable to start the cron process.');
        } elseif (0 !== $pid) {
            $written = fwrite($pidHandle, (string) $pid);
            fclose($pidHandle);

            if (false === $written) {
                throw new \RuntimeException('Unable to write the process file.');
            }

            $output->writeln(sprintf('<info>%s</info>', 'Command scheduler started in non-blocking mode...'));

            return Command::SUCCESS;
        }

        fclose($pidHandle);

        if (-1 === posix_setsid()) {
            throw new \RuntimeException('Unable to set the child process as session leader.');
        }

        $this->scheduler(new NullOutput(), $this->pidFile);

        // the forked child must never return into the caller
        exit(Command::SUCCESS);
    }

    /**
     * Create the PID file exclusively ("x" never follows an existing file or symlink).
     * A stale file of a scheduler that is no longer running is replaced.
     *
     * @return resource
     *
     * @throws \RuntimeException if the scheduler is already running or the file cannot be created
     */
    private function createPidFile()
    {
        $dir = dirname($this->pidFile);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Unable to create the directory of the process file "%s".', $this->pidFile));
        }

        if (file_exists($this->pidFile) || is_link($this->pidFile)) {
            $runningPid = $this->readPidFile($this->pidFile);

            if ($runningPid > 0 && posix_kill($runningPid, 0)) {
                throw new \RuntimeException(sprintf('The command scheduler is already running (PID %d).', $runningPid));
            }

            unlink($this->pidFile);
        }

        $handle = @fopen($this->pidFile, 'x');
        if (false === $handle) {
            throw new \RuntimeException(sprintf('Unable to create the process file "%s".', $this->pidFile));
        }

        return $handle;
    }

    /**
     * @throws \Symfony\Component\Console\Exception\ExceptionInterface
     */
    private function scheduler(OutputInterface $output, ?string $pidFile): void
    {
        $input = new ArrayInput([]);

        $console = $this->getApplication() ?? throw new \LogicException('The command is not registered in an application.');
        $command = $console->find('scheduler:execute');

        while (true) {
            $now = microtime(true);
            usleep((int) ((60 - fmod($now, 60)) * 1_000_000.0));

            if (null !== $pidFile && !file_exists($pidFile)) {
                break;
            }

            $command->run($input, $output);
            // detach all entities between runs (clear() takes no entity class since ORM 3)
            $this->em->clear();
        }
    }
}
