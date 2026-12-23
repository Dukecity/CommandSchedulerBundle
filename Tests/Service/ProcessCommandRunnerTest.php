<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Service\ProcessCommandRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

class ProcessCommandRunnerTest extends TestCase
{
    private const string CONSOLE = __DIR__.'/../App/process-console';

    /**
     * The arguments are separate process arguments: quotes are resolved, shell syntax is passed literally.
     */
    public function testArgumentsAreNotPassedThroughAShell(): void
    {
        $runner = new ProcessCommandRunner(self::CONSOLE, null, '/usr/bin/php');

        $this->assertSame(
            ['/usr/bin/php', self::CONSOLE, 'app:cmd', '--env=prod', '--no-interaction', 'first', 'two words', '--option=a b', '; rm -rf /'],
            $runner->buildCommandLine('app:cmd', 'first "two words" --option="a b" "; rm -rf /"', 'prod'),
        );
    }

    public function testWithoutArguments(): void
    {
        $runner = new ProcessCommandRunner(self::CONSOLE, null, 'php');

        $this->assertSame(['php', self::CONSOLE, 'app:cmd', '--env=test', '--no-interaction'], $runner->buildCommandLine('app:cmd', null, 'test'));
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function verbosityProvider(): iterable
    {
        yield 'quiet' => [OutputInterface::VERBOSITY_QUIET, '--quiet'];
        yield 'normal' => [OutputInterface::VERBOSITY_NORMAL, null];
        yield 'verbose' => [OutputInterface::VERBOSITY_VERBOSE, '-v'];
        yield 'very verbose' => [OutputInterface::VERBOSITY_VERY_VERBOSE, '-vv'];
        yield 'debug' => [OutputInterface::VERBOSITY_DEBUG, '-vvv'];
    }

    /**
     * The command logs with the verbosity of scheduler:execute, as in process.
     */
    #[DataProvider('verbosityProvider')]
    public function testVerbosityIsPassedOn(int $verbosity, ?string $flag): void
    {
        $commandLine = new ProcessCommandRunner(self::CONSOLE, null, 'php')->buildCommandLine('app:cmd', null, 'test', $verbosity);

        $this->assertSame($flag ?? '--no-interaction', end($commandLine));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function overridingArgumentsProvider(): iterable
    {
        yield 'long option' => ['--env=dev'];
        yield 'long option, separate value' => ['--env dev'];
        yield 'short option' => ['-e dev'];
        yield 'end of options' => ['-- first'];
    }

    /**
     * The scheduler decides about the environment, not the arguments of the scheduled command: the console script
     * (symfony/runtime) uses the first --env / -e before a "--".
     */
    #[DataProvider('overridingArgumentsProvider')]
    public function testArgumentsCannotOverrideTheOptionsOfTheScheduler(string $arguments): void
    {
        $commandLine = new ProcessCommandRunner(self::CONSOLE, null, 'php')->buildCommandLine('app:cmd', $arguments, 'prod', OutputInterface::VERBOSITY_VERBOSE);
        $input = new ArgvInput(array_slice($commandLine, 1));

        $this->assertSame('app:cmd', $input->getFirstArgument());
        $this->assertSame('prod', $input->getParameterOption(['--env', '-e'], null, true));
        $this->assertTrue($input->hasParameterOption('--no-interaction', true));
        $this->assertTrue($input->hasParameterOption('-v', true));
    }

    public function testMissingConsoleScript(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('console_path');

        new ProcessCommandRunner('/does/not/exist/console')->run('list', null, 'test', new BufferedOutput());
    }

    public function testRunReturnsTheExitCodeAndCapturesTheOutput(): void
    {
        $output = new BufferedOutput();

        $exitCode = new ProcessCommandRunner(self::CONSOLE)->run('app:exit', '3', 'test', $output);

        $this->assertSame(3, $exitCode);
        $this->assertStringContainsString('exiting with 3', $output->fetch());
    }

    public function testMissingPhpBinary(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The PHP binary could not be found.');

        new ProcessCommandRunner(self::CONSOLE, null, '')->buildCommandLine('app:cmd', null, 'test');
    }
}
