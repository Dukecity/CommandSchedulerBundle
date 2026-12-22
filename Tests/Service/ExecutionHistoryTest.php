<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\History\ScheduledCommandExecution;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ExecutionProfile;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The test kernel enables "execution_history" with keep: 3.
 */
class ExecutionHistoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private CommandSchedulerExecution $execution;
    private ExecutionHistory $history;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $container->get(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        $this->em = $container->get('doctrine')->getManager();
        $this->execution = $container->get(CommandSchedulerExecution::class);
        $this->history = $container->get(ExecutionHistory::class);
    }

    private function execute(int $id): void
    {
        $this->execution->execute($this->em->find(ScheduledCommand::class, $id), 'test');
    }

    public function testSuccessfulExecutionIsRecorded(): void
    {
        $this->execute(1);

        $executions = $this->history->findLatest(1);
        $this->assertCount(1, $executions);

        $execution = $executions[0];
        $this->assertSame(1, $execution->getScheduledCommandId());
        $this->assertSame('CommandTestOne', $execution->getName());
        $this->assertSame('debug:container', $execution->getCommand());
        $this->assertSame(ExecutionStatus::Succeeded, $execution->getStatus());
        $this->assertTrue($execution->isSuccessful());
        $this->assertSame(0, $execution->getReturnCode());
        $this->assertNull($execution->getMessage());
        $this->assertNotEmpty($execution->getHostname());
        $this->assertGreaterThanOrEqual($execution->getStartedAt(), $execution->getFinishedAt());
        $this->assertGreaterThanOrEqual(0.0, $execution->getDuration());
    }

    public function testFailedExecutionIsRecordedWithItsMessage(): void
    {
        // "scheduler:test" is excluded by the test configuration
        $this->execute(5);

        $execution = $this->history->findLatest(5)[0];
        $this->assertSame(ExecutionStatus::NotAllowed, $execution->getStatus());
        $this->assertSame(ExecutionResult::RETURN_CODE_ERROR, $execution->getReturnCode());
        $this->assertStringContainsString('scheduler:test', (string) $execution->getMessage());
    }

    public function testSkippedLockedCommandIsNotRecorded(): void
    {
        // fixture 2 is locked
        $this->execute(2);

        $this->assertSame([], $this->history->findLatest(2));
    }

    public function testOnlyTheLatestExecutionsAreKept(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->execute(1);
        }
        $this->execute(3);

        $ids = array_map(static fn (ScheduledCommandExecution $e): ?int => $e->getId(), $this->history->findLatest(1));

        $this->assertCount(3, $ids);
        // the newest three, other commands untouched
        $this->assertSame([5, 4, 3], $ids);
        $this->assertCount(1, $this->history->findLatest(3));
    }

    public function testLatestExecutionsOfAllCommands(): void
    {
        $this->execute(1);
        $this->execute(3);

        $names = array_map(static fn (ScheduledCommandExecution $e): string => $e->getName(), $this->history->findLatest(limit: 10));

        $this->assertSame(['CommandTestThree', 'CommandTestOne'], $names);
        $this->assertCount(1, $this->history->findLatest(limit: 1));
    }

    public function testRemovingACommandRemovesItsHistory(): void
    {
        $this->execute(1);
        $this->execute(3);

        $store = self::getContainer()->get(ScheduledCommandStore::class);
        $store->remove($store->find(1));

        $this->assertSame([], $this->history->findLatest(1));
        $this->assertCount(1, $this->history->findLatest(3));
    }

    /**
     * E.g. the table was not created: the command is still unlocked and the scheduler keeps running.
     */
    public function testFailingHistoryDoesNotLeaveTheCommandLocked(): void
    {
        $container = self::getContainer();
        $store = $container->get(ScheduledCommandStore::class);

        $failingHistory = new class($store) extends ExecutionHistory {
            public function record($scheduledCommand, $result, $profile): ScheduledCommandExecution
            {
                throw new \RuntimeException('no such table: scheduled_command_execution');
            }
        };

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = $level.': '.$message;
            }
        };

        $execution = new CommandSchedulerExecution(
            self::$kernel,
            '',
            $logger,
            $container->get('event_dispatcher'),
            $container->get('doctrine'),
            'default',
            $store,
            $container->get(ScheduledCommandLocker::class),
            $container->get(CommandPolicy::class),
            null,
            $failingHistory,
        );

        $result = $execution->execute($this->em->find(ScheduledCommand::class, 1), 'test');

        $this->assertTrue($result->isSuccessful());
        $this->em->clear();
        $command = $this->em->find(ScheduledCommand::class, 1);
        $this->assertFalse($command->isLocked());
        $this->assertSame(0, $command->getLastReturnCode());
        $this->assertContains('error: ScheduledCommand execution could not be stored in the execution history', $logger->messages);
    }

    public function testLongMessagesAreTruncated(): void
    {
        $command = $this->em->find(ScheduledCommand::class, 1);
        $now = new \DateTimeImmutable('2026-01-01 10:00:00.250000');

        $execution = ScheduledCommandExecution::fromResult(
            $command,
            ExecutionResult::fromThrowable(new \RuntimeException(str_repeat('x', 5000))),
            new ExecutionProfile($now, $now->modify('+1500 milliseconds')),
        );

        $this->assertSame(ScheduledCommandExecution::MAX_MESSAGE_LENGTH, mb_strlen((string) $execution->getMessage()));
        $this->assertStringEndsWith('…', (string) $execution->getMessage());
        $this->assertEqualsWithDelta(1.5, $execution->getDuration(), 0.001);
        $this->assertSame(ExecutionStatus::Error, $execution->getStatus());
    }

    public function testKeepMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ExecutionHistory(self::getContainer()->get(ScheduledCommandStore::class), 0);
    }
}
