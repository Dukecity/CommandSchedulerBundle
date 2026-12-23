<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Class AddCommandTest.
 */
abstract class AbstractCommandTestCase extends WebTestCase
{
    use TypedTestHelpers;

    protected AbstractDatabaseTool $databaseTool;
    protected EntityManagerInterface $em;
    protected ?CommandTester $commandTester;

    /**
     * {@inheritdoc}
     */
    public function setUp(): void
    {
        self::bootKernel();

        $this->em = self::entityManager();

        $this->databaseTool = self::databaseTool();
    }

    /**
     * This helper method abstracts the boilerplate code needed to test the
     * execution of a command.
     *
     * @see https://symfony.com/doc/current/console.html#testing-commands
     *
     * @param class-string<Command> $commandClass
     * @param array<string, mixed>  $arguments
     * @param list<string>          $inputs
     */
    protected function executeCommand(string $commandClass, array $arguments = [], array $inputs = [], int $expectedExitCode = 0): CommandTester
    {
        // this uses a special testing container that allows you to fetch private services

        if (!is_subclass_of($commandClass, Command::class)) {
            throw new \InvalidArgumentException('Not a command class');
        }

        $cmd = self::service($commandClass);
        $cmd->setApplication(new Application('Test'));

        $commandTester = new CommandTester($cmd);
        $commandTester->setInputs($inputs);
        $result = $commandTester->execute($arguments, ['capture_stderr_separately' => true]);

        if ($result !== $expectedExitCode) {
            /* @noinspection ForgottenDebugOutputInspection */
            // var_dump('error-output:');
            var_dump($commandTester->getDisplay());
            // var_dump($commandTester->getErrorOutput());
        }

        $this->assertSame($expectedExitCode, $result);

        return $commandTester;
    }

    /**
     * Join the console output into one line (SymfonyStyle wraps long messages).
     */
    protected function normalize(string $output): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $output));
    }

    protected function loadScheduledCommandFixtures(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
    }
}
