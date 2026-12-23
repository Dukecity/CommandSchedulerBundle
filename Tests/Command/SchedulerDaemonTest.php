<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\SchedulerLimits;
use Dukecity\CommandSchedulerBundle\Command\StartSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The loop of scheduler:start (blocking mode), with a mock clock instead of waiting for real minutes.
 */
class SchedulerDaemonTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    private MockClock $clock;
    private StartSchedulerCommand $command;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadScheduledCommandFixtures();

        $this->clock = new MockClock('2026-01-01 10:00:30');
        $this->command = new StartSchedulerCommand(
            self::service(ScheduledCommandStore::class),
            '/does/not/matter.pid',
            $this->clock,
        );

        $application = new Application(self::bootedKernel());
        $application->addCommand($this->command);
    }

    /**
     * @param array<string, string> $options
     */
    private function runScheduler(array $options): string
    {
        $tester = new CommandTester($this->command);
        $this->assertSame(0, $tester->execute(['--blocking' => true] + $options));

        return $tester->getDisplay();
    }

    public function testRunsAtTheStartOfEveryMinuteUntilMaxRuns(): void
    {
        $output = $this->runScheduler(['--max-runs' => '2']);

        $this->assertStringContainsString('stopped: 2 run(s) done (--max-runs)', $output);
        $this->assertSame('10:02:00', $this->clock->now()->format('H:i:s'));

        // scheduler:execute ran: the due fixture command 1 was executed
        $this->em->clear();
        $this->assertNotNull(self::findCommand(1, $this->em)->getLastReturnCode());
    }

    public function testTimeLimit(): void
    {
        // runs at 10:01:00 (30 s) and 10:02:00 (90 s)
        $output = $this->runScheduler(['--time-limit' => '90']);

        $this->assertStringContainsString('time limit of 90 seconds reached', $output);
        $this->assertSame('10:02:00', $this->clock->now()->format('H:i:s'));
    }

    public function testMemoryLimit(): void
    {
        $output = $this->runScheduler(['--memory-limit' => '1K']);

        $this->assertStringContainsString('memory limit of 1024 bytes reached', $output);
        $this->assertSame('10:01:00', $this->clock->now()->format('H:i:s'));
    }

    /**
     * SIGTERM / SIGINT (scheduler:stop) stop the scheduler before the next run, never during one.
     */
    public function testSignalStopsTheScheduler(): void
    {
        $this->assertFalse($this->command->handleSignal(\defined('SIGTERM') ? \SIGTERM : 15));

        $output = $this->runScheduler([]);

        $this->assertStringContainsString('stopped: signal received', $output);
        $this->assertSame('10:00:30', $this->clock->now()->format('H:i:s'));
    }

    public function testSubscribesToTerminationSignals(): void
    {
        if (!\defined('SIGTERM')) {
            self::markTestSkipped('The pcntl extension is required.');
        }

        $this->assertSame([\SIGTERM, \SIGINT], $this->command->getSubscribedSignals());
    }

    /**
     * A failing scheduler:execute (e.g. the database is unreachable) is logged, the scheduler keeps running.
     */
    public function testFailingRunDoesNotStopTheScheduler(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                \assert(\is_string($level));
                $this->records[] = [$level, (string) $message, $context];
            }
        };

        $this->command = new StartSchedulerCommand(
            self::service(ScheduledCommandStore::class),
            '/does/not/matter.pid',
            $this->clock,
            $logger,
        );

        $application = new Application(self::bootedKernel());
        $application->addCommand($this->command);
        $application->addCommand(new class extends Command {
            public function __construct()
            {
                parent::__construct('scheduler:execute');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                throw new \RuntimeException('database unreachable');
            }
        });

        // -v: blocking mode shows the output of the runs only when verbose
        $tester = new CommandTester($this->command);
        $this->assertSame(0, $tester->execute(['--blocking' => true, '--max-runs' => '2'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));
        $output = $tester->getDisplay();

        $this->assertStringContainsString('scheduler:execute failed: database unreachable', $output);
        $this->assertStringContainsString('stopped: 2 run(s) done (--max-runs)', $output);
        $this->assertSame('10:02:00', $this->clock->now()->format('H:i:s'));

        $this->assertCount(2, $logger->records);
        $this->assertSame('error', $logger->records[0][0]);
        $exception = $logger->records[0][2]['exception'];
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertSame('database unreachable', $exception->getMessage());
    }

    /**
     * A run that closes the entity manager (e.g. a database error) does not break the following runs.
     */
    public function testClosedEntityManagerIsResetAfterARun(): void
    {
        $store = self::service(ScheduledCommandStore::class);
        $managerName = self::getContainer()->getParameter('dukecity_command_scheduler.doctrine_manager');
        $this->assertIsString($managerName);

        $this->command = new StartSchedulerCommand(
            $store,
            '/does/not/matter.pid',
            $this->clock,
            null,
            self::service(ManagerRegistry::class, 'doctrine'),
            $managerName,
        );

        $failingRun = new class($store) extends Command {
            /** @var list<bool> is the entity manager open when the run starts? */
            public array $openAtStart = [];

            public function __construct(private readonly ScheduledCommandStore $store)
            {
                parent::__construct('scheduler:execute');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $entityManager = $this->store->getEntityManager();
                $this->openAtStart[] = $entityManager->isOpen();
                // usable again: a query works
                $this->store->findAll();

                $entityManager->close();

                throw new \RuntimeException('database error');
            }
        };

        $application = new Application(self::bootedKernel());
        $application->addCommand($this->command);
        $application->addCommand($failingRun);

        $this->runScheduler(['--max-runs' => '3']);

        $this->assertSame([true, true, true], $failingRun->openAtStart);
        $this->assertTrue($store->getEntityManager()->isOpen());
    }

    /**
     * The connection does not idle between the runs (the database server may drop it).
     */
    public function testConnectionIsClosedAfterEachRun(): void
    {
        $this->runScheduler(['--max-runs' => '1']);

        $this->assertFalse(self::service(ScheduledCommandStore::class)->getEntityManager()->getConnection()->isConnected());
    }

    /**
     * @return iterable<string, array{array<string, string|int>}>
     */
    public static function invalidOptionsProvider(): iterable
    {
        yield 'time limit 0' => [['--time-limit' => '0']];
        yield 'time limit text' => [['--time-limit' => 'soon']];
        yield 'max runs negative' => [['--max-runs' => '-1']];
        yield 'memory limit unit' => [['--memory-limit' => '12T']];
        yield 'memory limit 0' => [['--memory-limit' => '0M']];
        yield 'memory limit int' => [['--memory-limit' => 128]];
    }

    /**
     * @param array<string, string|int> $options
     */
    #[DataProvider('invalidOptionsProvider')]
    public function testInvalidOptions(array $options): void
    {
        $this->expectException(InvalidOptionException::class);

        new CommandTester($this->command)->execute(['--blocking' => true] + $options);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function bytesProvider(): iterable
    {
        yield 'bytes' => ['2048', 2048];
        yield 'kilobytes' => ['512K', 512 * 1024];
        yield 'megabytes' => ['128M', 128 * 1024 ** 2];
        yield 'gigabytes lower case' => ['1g', 1024 ** 3];
        yield 'with B' => ['64MB', 64 * 1024 ** 2];
    }

    #[DataProvider('bytesProvider')]
    public function testParseBytes(string $value, int $expected): void
    {
        $this->assertSame($expected, SchedulerLimits::parseBytes($value));
    }

    /**
     * Without a manager registry a closed entity manager can't be reset: this is logged.
     */
    public function testClosedEntityManagerWithoutRegistryIsLogged(): void
    {
        $store = self::service(ScheduledCommandStore::class);
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                \assert(\is_string($level));
                $this->messages[] = $level.': '.$message;
            }
        };
        $this->command = new StartSchedulerCommand($store, '/does/not/matter.pid', $this->clock, $logger);

        $application = new Application(self::bootedKernel());
        $application->addCommand($this->command);
        $application->addCommand(new class($store) extends Command {
            public function __construct(private readonly ScheduledCommandStore $store)
            {
                parent::__construct('scheduler:execute');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $this->store->getEntityManager()->close();

                return self::SUCCESS;
            }
        });

        $this->runScheduler(['--max-runs' => '1']);

        $this->assertSame(['error: The entity manager was closed by a run and cannot be reset: the following runs will fail'], $logger->messages);
    }
}
