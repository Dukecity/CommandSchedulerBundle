<?php

/** @noinspection ALL */

namespace Dukecity\CommandSchedulerBundle\Command;

use Doctrine\Persistence\ManagerRegistry;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Code originally taken from https://github.com/Cron/Symfony-Bundle/blob/2.1.0/Command/CronStartCommand.php
 * License: MIT (according to https://github.com/Cron/Symfony-Bundle/blob/2.1.0/LICENSE)
 * Original author: Alexander Lokhman <alex.lokhman@gmail.com>.
 *
 * Adaption to CommandSchedulerBundle by Christoph Singer <singer@webagentur72.de>
 */
#[AsCommand(name: 'scheduler:start', description: 'Runs scheduler:execute at the start of every minute')]
class StartSchedulerCommand extends Command
{
    use SchedulerPidFileTrait;

    public const string FORK_DEPRECATION = 'The background mode of scheduler:start (without --blocking, stopped with scheduler:stop) is deprecated and will be removed in 8.0: run "scheduler:start --blocking" under a process manager (systemd, supervisor) or use the option "symfony_scheduler".';

    private readonly ClockInterface $clock;
    private readonly LoggerInterface $logger;

    /** Set by SIGTERM / SIGINT (scheduler:stop): the scheduler stops after the current run. */
    private bool $shouldStop = false;

    public function __construct(
        private readonly ScheduledCommandStore $store,
        private readonly string $pidFile,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
        private readonly ?ManagerRegistry $managerRegistry = null,
        private readonly string $managerName = 'default',
    ) {
        $this->clock = $clock ?? new NativeClock();
        $this->logger = $logger ?? new NullLogger();
        parent::__construct();
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return array_values(array_filter([
            \defined('SIGTERM') ? \SIGTERM : null,
            \defined('SIGINT') ? \SIGINT : null,
        ]));
    }

    /**
     * Finish the running scheduler:execute, then stop (a scheduled command is never interrupted halfway).
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->shouldStop = true;

        return false;
    }

    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this->addOption('blocking', 'b', InputOption::VALUE_NONE, 'Run in the foreground (without it the scheduler forks into the background: deprecated)')
            ->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Stop after this number of seconds (after the current run)')
            ->addOption('memory-limit', null, InputOption::VALUE_REQUIRED, 'Stop when the memory usage exceeds this limit after a run, e.g. 128M')
            ->addOption('max-runs', null, InputOption::VALUE_REQUIRED, 'Stop after this number of scheduler:execute runs')
        ->setHelp(<<<'HELP'
The <info>%command.name%</info> command runs <comment>scheduler:execute</comment> at the start of every minute,
instead of a cron job. Run it in the foreground under a process manager (systemd, supervisor) that restarts it,
with limits so memory and state don't build up:

<info>php %command.full_name% --blocking --time-limit=3600 --memory-limit=128M</info>

SIGTERM and SIGINT stop it after the current run, never during one. Enable the option
<comment>process_isolation</comment>: otherwise a fatal error of a scheduled command stops the scheduler.

Without <comment>--blocking</comment> the scheduler forks into the background (requires pcntl) and is stopped with
<comment>scheduler:stop</comment>. This mode is deprecated since 7.0 and will be removed in 8.0: nothing restarts
the background process when it dies. Apps that run Messenger workers can use the option
<comment>symfony_scheduler</comment> instead.
HELP
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limits = SchedulerLimits::fromInput($input);

        if ($input->getOption('blocking')) {
            $output->writeln(sprintf('<info>%s</info>', 'Starting command scheduler in blocking mode. Press CTRL+C to cancel'));
            $stopReason = $this->scheduler($output->isVerbose() ? $output : new NullOutput(), null, $limits);
            $output->writeln(sprintf('<info>Command scheduler stopped: %s</info>', $stopReason));

            return Command::SUCCESS;
        }

        trigger_deprecation('dukecity/command-scheduler-bundle', '7.0', self::FORK_DEPRECATION);
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $errorOutput->writeln(sprintf('<comment>%s</comment>', self::FORK_DEPRECATION));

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
            // the lock stays: the child shares the locked file description until it exits
            fclose($pidHandle);

            if (false === $written) {
                throw new \RuntimeException('Unable to write the process file.');
            }

            $output->writeln(sprintf('<info>%s</info>', 'Command scheduler started in non-blocking mode...'));

            return Command::SUCCESS;
        }

        // $pidHandle stays open (and locked) as long as the scheduler runs, see SchedulerPidFileTrait
        if (-1 === posix_setsid()) {
            throw new \RuntimeException('Unable to set the child process as session leader.');
        }

        $this->scheduler(new NullOutput(), $this->pidFile, $limits);

        // stopped by a limit: remove the PID file, unless scheduler:stop did already (or another scheduler owns it)
        $this->removeOwnPidFile();
        fclose($pidHandle);

        $this->terminate();
    }

    /**
     * End the forked child: it must never return into the caller.
     *
     * @codeCoverageIgnore exit() would end the test run
     */
    protected function terminate(): never
    {
        exit(Command::SUCCESS);
    }

    /**
     * Create and lock the PID file exclusively ("x" never follows an existing file or symlink).
     * A stale file (not locked: the scheduler is no longer running) is replaced, whatever process has its PID now.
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

            if ($this->isPidFileLocked($this->pidFile)) {
                throw new \RuntimeException(sprintf('The command scheduler is already running (PID %d).', $runningPid));
            }

            unlink($this->pidFile);
        }

        // "e": processes started by the scheduler (process isolation) must not inherit the descriptor and its lock
        $handle = @fopen($this->pidFile, 'xe');
        if (false === $handle) {
            throw new \RuntimeException(sprintf('Unable to create the process file "%s".', $this->pidFile));
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new \RuntimeException(sprintf('Unable to lock the process file "%s".', $this->pidFile));
        }

        return $handle;
    }

    private function removeOwnPidFile(): void
    {
        if (is_file($this->pidFile) && !is_link($this->pidFile) && trim((string) @file_get_contents($this->pidFile)) === (string) getmypid()) {
            @unlink($this->pidFile);
        }
    }

    /**
     * Run scheduler:execute at the start of every minute until a stop condition is met.
     *
     * @return string why the scheduler stopped
     *
     * @throws \Symfony\Component\Console\Exception\ExceptionInterface
     */
    private function scheduler(OutputInterface $output, ?string $pidFile, SchedulerLimits $limits): string
    {
        $console = $this->getApplication() ?? throw new \LogicException('The command is not registered in an application.');
        $command = $console->find('scheduler:execute');

        $startedAt = $this->clock->now();
        $runs = 0;

        while (true) {
            $stopReason = $this->waitForNextMinute($pidFile);
            if (null !== $stopReason) {
                return $stopReason;
            }

            try {
                $command->run(new ArrayInput([]), $output);
            } catch (\Throwable $e) {
                // one failed run (e.g. the database is unreachable) must not stop the scheduler: the next minute retries.
                // The forked scheduler has no output, the logger is the only place the error shows up.
                $this->logger->error('scheduler:execute failed, the scheduler keeps running', [
                    'exception' => $e,
                    'message' => $e->getMessage(),
                ]);
                $output->writeln(sprintf('<error>scheduler:execute failed: %s</error>', $e->getMessage()));
            }
            ++$runs;

            $this->resetState();

            $stopReason = $this->shouldStop ? 'signal received' : $limits->reached($runs, $this->clock->now()->getTimestamp() - $startedAt->getTimestamp(), memory_get_usage(true));
            if (null !== $stopReason) {
                return $stopReason;
            }
        }
    }

    /**
     * Sleep until the next minute starts, checking every second whether the scheduler must stop.
     *
     * @return string|null why the scheduler must stop, null at the start of the next minute
     */
    private function waitForNextMinute(?string $pidFile): ?string
    {
        $now = (float) $this->clock->now()->format('U.u');
        $nextMinute = (floor($now / 60) + 1) * 60;

        while (true) {
            if ($this->shouldStop) {
                return 'signal received';
            }

            if (null !== $pidFile && !file_exists($pidFile)) {
                return 'PID file removed';
            }

            $remaining = $nextMinute - (float) $this->clock->now()->format('U.u');
            if ($remaining <= 0) {
                return null;
            }

            $this->clock->sleep(min(1.0, $remaining));
        }
    }

    /**
     * No state survives a run: detached entities, and a closed connection (it reconnects on the next query) instead
     * of one that idles for a minute and may be dropped by the database server ("server has gone away").
     * A closed entity manager (a failed run, e.g. a database error) is reset, otherwise every following run fails.
     */
    private function resetState(): void
    {
        $entityManager = $this->store->getEntityManager();

        if (!$entityManager->isOpen()) {
            if (null === $this->managerRegistry) {
                $this->logger->error('The entity manager was closed by a run and cannot be reset: the following runs will fail');
            } else {
                $this->logger->notice('The entity manager was closed by a run, resetting it', ['manager' => $this->managerName]);
                // resets the (lazy) entity manager in place: the store keeps working with the same instance
                $this->managerRegistry->resetManager($this->managerName);
            }
        }

        $this->store->clear();
        // also rolls back a transaction a failed run may have left open
        $entityManager->getConnection()->close();

        gc_collect_cycles();
    }
}
