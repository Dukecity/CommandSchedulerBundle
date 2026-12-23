<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs a scheduled command in its own PHP process (option "process_isolation").
 *
 * A fatal error, an exit() or a memory leak of the command ends only its process: the scheduler records the
 * failure, releases the lock and continues with the next command. The command shares no Doctrine state with
 * the scheduler.
 *
 * The arguments are passed as separate process arguments, never through a shell.
 */
final class ProcessCommandRunner
{
    /**
     * @param string   $consolePath the console script of the application, e.g. %kernel.project_dir%/bin/console
     * @param int|null $timeout     seconds after which the process is stopped, null: no timeout
     */
    public function __construct(
        private readonly string $consolePath,
        private readonly ?int $timeout = null,
        private readonly ?string $phpBinary = null,
    ) {
    }

    /**
     * @param int|null $timeout seconds, overrides the timeout of the runner (timeout of the scheduled command)
     *
     * @return int the exit code of the process
     *
     * @throws ProcessTimedOutException if the command runs longer than the timeout
     * @throws \RuntimeException        if the console script does not exist or PHP cannot be found
     */
    public function run(string $commandName, ?string $arguments, string $env, OutputInterface $output, ?int $timeout = null): int
    {
        $process = new Process($this->buildCommandLine($commandName, $arguments, $env, $output->getVerbosity()));
        $process->setTimeout($timeout ?? $this->timeout);

        return $process->run(static function (string $type, string $buffer) use ($output): void {
            $output->write($buffer, false, OutputInterface::OUTPUT_RAW);
        });
    }

    /**
     * @return list<string>
     */
    public function buildCommandLine(string $commandName, ?string $arguments, string $env, int $verbosity = OutputInterface::VERBOSITY_NORMAL): array
    {
        if (!is_file($this->consolePath)) {
            throw new \RuntimeException(sprintf('The console script "%s" (option "console_path") does not exist.', $this->consolePath));
        }

        $php = $this->phpBinary ?? new PhpExecutableFinder()->find(false);
        if (false === $php || '' === $php) {
            throw new \RuntimeException('The PHP binary could not be found.');
        }

        // the same tokenization as for the in-process execution (quotes, escaped spaces)
        $tokens = new StringInput((string) $arguments)->getRawTokens();

        $verbosityFlag = match (true) {
            $verbosity <= OutputInterface::VERBOSITY_QUIET => '--quiet',
            $verbosity >= OutputInterface::VERBOSITY_DEBUG => '-vvv',
            $verbosity >= OutputInterface::VERBOSITY_VERY_VERBOSE => '-vv',
            $verbosity >= OutputInterface::VERBOSITY_VERBOSE => '-v',
            default => null,
        };

        // The options of the scheduler come first: the console uses the first --env and ignores options after "--",
        // so the arguments of the scheduled command can't change the environment.
        $options = ['--env='.$env, '--no-interaction'];
        if (null !== $verbosityFlag) {
            $options[] = $verbosityFlag;
        }

        return [$php, $this->consolePath, $commandName, ...$options, ...$tokens];
    }
}
