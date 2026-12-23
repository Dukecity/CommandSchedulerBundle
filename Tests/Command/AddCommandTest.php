<?php

/** @noinspection PhpArrayShapeAttributeCanBeAddedInspection */

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\AddCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @phpstan-type ValidCommandInput array{name: string, cmd: string, arguments: string, cronExpression: string, priority?: int, logFile?: string, executeImmediately?: bool, disabled?: bool}
 * @phpstan-type CommandInput array{name?: string, cmd?: string, arguments?: string, cronExpression?: string, priority?: int|string, logFile?: string, executeImmediately?: bool, disabled?: bool|string, xxxx?: string}
 */
class AddCommandTest extends AbstractCommandTestCase
{
    /** @var CommandInput */
    private array $testCommand = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->testCommand = [
            'name' => 'myCommand',
            'cmd' => 'debug:router',
            'arguments' => '',
            'cronExpression' => '@daily',
            'priority' => 10,
            'logFile' => 'mycommand.log',
            'executeImmediately' => false,
            'disabled' => false,
        ];
    }

    /**
     * Check.
     */
    public function testDuplicateAdd(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // Add command
        $output = $this->executeCommand(AddCommand::class, $this->testCommand)->getDisplay();
        $this->assertStringContainsString('successfully', $output);

        // Check if in DB
        $cmd_check = self::findCommandByName('myCommand', $this->em);
        self::assertSame(10, $cmd_check->getPriority());
        // $this->assertInstanceOf($cmd_check, ScheduledCommand);

        // Fails now
        $output = $this->executeCommand(AddCommand::class, $this->testCommand, [], 1)->getDisplay();
        $this->assertStringContainsString('Could not', $output);

        $output = $this->executeCommand(AddCommand::class, [
            'name' => 'myCommand',
            'cmd' => 'debug:router',
            'arguments' => '',
            'cronExpression' => '@daily',
        ], [], 1)->getDisplay();
        $this->assertStringContainsString('Could not', $output);
    }

    /**
     * Test scheduler:add with given command name.
     *
     * @param ValidCommandInput $command
     */
    #[DataProvider('getValidValues')]
    public function testAdd(array $command): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // Add command
        $output = $this->executeCommand(AddCommand::class, $command)->getDisplay();
        $this->assertStringContainsString('successfully', $output);

        // Check if in DB
        $cmd_check = $this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => $command['name']]);

        $this->assertInstanceOf(ScheduledCommand::class, $cmd_check);
        self::assertSame($command['name'], $cmd_check->getName());
        self::assertSame($command['cmd'], $cmd_check->getCommand());
        self::assertSame($command['arguments'], $cmd_check->getArguments());
        self::assertSame($command['cronExpression'], $cmd_check->getCronExpression());
        self::assertSame($command['priority'] ?? 0, $cmd_check->getPriority());
        self::assertSame($command['logFile'] ?? '', $cmd_check->getLogFile());
        self::assertSame($command['executeImmediately'] ?? false, $cmd_check->isExecuteImmediately());
        self::assertSame($command['disabled'] ?? false, $cmd_check->isDisabled());
    }

    /**
     * @return array<string, array{command: ValidCommandInput}>
     */
    public static function getValidValues(): array
    {
        return [
            'command1' => ['command' => [
                'name' => 'myCommand',
                'cmd' => 'debug:router',
                'arguments' => '',
                'cronExpression' => '@daily',
                'priority' => 10,
                'logFile' => 'mycommand.log',
                'executeImmediately' => false,
                'disabled' => false,
            ]],
            'command2' => ['command' => [
                'name' => 'negativePriority',
                'cmd' => 'debug:router',
                'arguments' => 'env="test"',
                'cronExpression' => '@daily',
                'priority' => -40,
                'logFile' => '',
                'executeImmediately' => true,
                'disabled' => true,
            ]],
            'minimumParameters' => ['command' => [
                'name' => 'myCommand',
                'cmd' => 'debug:router',
                'arguments' => '',
                'cronExpression' => '@daily',
            ]],
        ];
    }

    /**
     * scheduler:add validates like the GUI (it used to store anything, e.g. dangerous commands or an empty name).
     *
     * @param ValidCommandInput $command
     */
    #[DataProvider('getRejectedValues')]
    public function testAddRejectsInvalidValues(array $command, string $expectedMessage): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(AddCommand::class, $command, [], 1)->getDisplay();

        $this->assertStringContainsString('Could not add the command', $output);
        $this->assertStringContainsString($expectedMessage, (string) preg_replace('/\s+/', ' ', $output));
        $this->assertNull($this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => $command['name']]));
    }

    /**
     * @return iterable<string, array{ValidCommandInput, string}>
     */
    public static function getRejectedValues(): iterable
    {
        $valid = ['name' => 'rejected', 'cmd' => 'debug:router', 'arguments' => '', 'cronExpression' => '@daily'];

        yield 'empty name' => [['name' => ''] + $valid, 'name: This value should not be blank.'];
        yield 'invalid cron expression' => [['cronExpression' => 'not a cron'] + $valid, 'cronExpression: The string "not a cron" is not a valid cron expression.'];
        yield 'dangerous command' => [['cmd' => 'doctrine:query:sql'] + $valid, 'command: The command "doctrine:query:sql" is not allowed'];
        // config_test.yml: excluded_command_namespaces "scheduler"
        yield 'excluded namespace' => [['cmd' => 'scheduler:list'] + $valid, 'command: The command "scheduler:list" is not allowed'];
        yield 'unknown command' => [['cmd' => 'debug:rout'] + $valid, 'command: The command "debug:rout" does not exist.'];
        yield 'log file outside the log directory' => [['logFile' => '../escape.log'] + $valid, 'logFile:'];
    }

    public function testInvalidArguments(): void
    {
        $command = $this->testCommand;
        $command['xxxx'] = 'avc';
        $this->expectException(\InvalidArgumentException::class);
        $this->executeCommand(AddCommand::class, $command)->getDisplay();
    }

    /**
     * @param CommandInput $command
     */
    #[DataProvider('getInvalidRuntimeValues')]
    public function testInvalidRuntimeValues(array $command = []): void
    {
        $this->expectException(\RuntimeException::class);
        $this->executeCommand(AddCommand::class, $command)->getDisplay();
    }

    /**
     * @return array<string, array{command: CommandInput}>
     */
    public static function getInvalidRuntimeValues(): array
    {
        return [
            'requiredParameterMissing1' => ['command' => [
                'name' => 'myCommand',
            ]],
            'requiredParameterMissing3' => ['command' => [
                'name' => 'myCommand',
                'cmd' => 'debug:router',
                'arguments' => '',
            ]],
        ];
    }

    /**
     * @param CommandInput $command
     */
    #[DataProvider('getInvalidValues')]
    public function testInvalidValues(array $command = []): void
    {
        // an empty table: a failure must not come from a duplicate name of an earlier test
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(AddCommand::class, $command, [], 1)->getDisplay();

        // Symfony\Component\Console\Exception\RuntimeException: Not enough arguments (missing: "name, cmd, arguments, cronExpression").
        // Could not add the command
        $this->assertStringNotContainsString('successfully', $output);
    }

    /**
     * @return array<string, array{command: CommandInput}>
     */
    public static function getInvalidValues(): array
    {
        return [
            'cmdNotAvailable' => ['command' => [
                'name' => 'myCommand',
                'cmd' => 'debug:rout',
                'arguments' => '',
                'cronExpression' => '@daily',
                'priority' => 10,
                'logFile' => 'mycommand.log',
                'executeImmediately' => false,
                'disabled' => false,
            ]],
            'wrongDatatypPriority' => ['command' => [
                'name' => 'myCommand',
                'cmd' => 'debug:rout',
                'arguments' => '',
                'cronExpression' => '@daily',
                'priority' => 'a2',
            ]],
            'wrongCronExpression' => ['command' => [
                'name' => 'myCommand',
                'cmd' => 'debug:rout',
                'arguments' => '',
                'cronExpression' => 'ABC',
            ]],
        ];
    }

    public function testAddWithTimeoutAndWithoutCatchUp(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(AddCommand::class, [
            'name' => 'with-timeout',
            'cmd' => 'debug:router',
            'arguments' => '',
            'cronExpression' => '@daily',
            '--timeout' => '120',
            '--no-catch-up' => true,
        ])->getDisplay();
        $this->assertStringContainsString('successfully', $output);

        $command = self::findCommandByName('with-timeout');
        $this->assertSame(120, $command->getTimeout());
        $this->assertFalse($command->isCatchUp());
    }

    public function testAddRejectsAnInvalidTimeout(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(AddCommand::class, [
            'name' => 'bad-timeout',
            'cmd' => 'debug:router',
            'arguments' => '',
            'cronExpression' => '@daily',
            '--timeout' => 'soon',
        ], [], 1)->getDisplay();

        $this->assertStringContainsString('timeout', $output);
    }

    public function testAddWithRetries(): void
    {
        $this->loadScheduledCommandFixtures();

        $this->executeCommand(AddCommand::class, [
            'name' => 'with-retries',
            'cmd' => 'debug:router',
            'arguments' => '',
            'cronExpression' => '@daily',
            '--retries' => '3',
            '--retry-delay' => '120',
        ]);

        $command = self::findCommandByName('with-retries');
        $this->assertSame([3, 120], [$command->getRetries(), $command->getRetryDelay()]);
    }

    public function testAddRejectsInvalidRetries(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(AddCommand::class, [
            'name' => 'bad-retries',
            'cmd' => 'debug:router',
            'arguments' => '',
            'cronExpression' => '@daily',
            '--retries' => 'many',
            '--retry-delay' => '0',
        ], [], 1)->getDisplay();

        $this->assertStringContainsString('retries', $output);
        $this->assertStringContainsString('retryDelay', $output);
    }
}
