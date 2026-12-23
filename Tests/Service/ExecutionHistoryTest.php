<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use App\Tests\App\RecordingNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\History\ScheduledCommandExecution;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Notification\CommandFailedNotification;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ExecutionProfile;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\RefusingTrigger;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Psr\Log\AbstractLogger;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;

/**
 * The test kernel enables "execution_history" with keep: 3.
 */
class ExecutionHistoryTest extends KernelTestCase
{
    use RefusingTrigger;
    use TypedTestHelpers;

    private EntityManagerInterface $em;
    private CommandSchedulerExecution $execution;
    private ExecutionHistory $history;

    protected function setUp(): void
    {
        self::bootKernel();

        self::service(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        $this->em = self::entityManager();
        $this->execution = self::service(CommandSchedulerExecution::class);
        $this->history = self::service(ExecutionHistory::class);
    }

    private function execute(int $id): void
    {
        $this->execution->execute(self::findCommand($id, $this->em), 'test');
    }

    public function testSuccessfulExecutionIsRecorded(): void
    {
        $this->execute(1);

        $executions = $this->history->findLatest(1);
        $this->assertCount(1, $executions);

        $execution = $executions[0];
        $this->assertSame(1, $execution->getScheduledCommandId());
        $this->assertSame('CommandTestOne', $execution->getName());
        $this->assertSame('debug:event-dispatcher', $execution->getCommand());
        $this->assertSame(ExecutionStatus::Succeeded, $execution->getStatus());
        $this->assertTrue($execution->isSuccessful());
        $this->assertSame(0, $execution->getReturnCode());
        $this->assertNull($execution->getMessage());
        $this->assertNotEmpty($execution->getHostname());
        $this->assertGreaterThanOrEqual($execution->getStartedAt(), $execution->getFinishedAt());
        $this->assertGreaterThanOrEqual(0.0, $execution->getDuration());
    }

    /**
     * The end of the output, also without a log file (option "execution_history.output_length", default 4000).
     */
    public function testTheEndOfTheOutputIsRecorded(): void
    {
        $this->assertSame(4000, $this->history->getOutputLength());

        $this->execute(1);

        $output = (string) $this->history->findLatest(1)[0]->getOutput();
        $this->assertSame(4000, mb_strlen($output), 'debug:event-dispatcher writes more');
        $this->assertStringStartsWith('…', $output);
    }

    /**
     * Option "failure_notification" of the test application (recipients: ops@example.com): sent right after the
     * failed run, with the end of its output.
     */
    public function testFailureIsNotifiedRightAway(): void
    {
        $notifier = self::service(RecordingNotifier::class);

        $this->execute(1);
        $this->assertSame([], $notifier->notifications(), 'succeeded');

        // "scheduler:test" is excluded by the test configuration
        $this->execute(5);

        $this->assertCount(1, $notifier->notifications());
        [$notification, $recipients] = $notifier->notifications()[0];
        $this->assertInstanceOf(CommandFailedNotification::class, $notification);
        $this->assertStringStartsWith('Scheduled command "CommandTestFive" failed on ', $notification->getSubject());
        $this->assertStringContainsString("End of the output:\nThe command \"scheduler:test\" is not allowed", $notification->getContent());
        $this->assertSame('ops@example.com', $recipients[0] instanceof EmailRecipientInterface ? $recipients[0]->getEmail() : null);
    }

    public function testExceptionIsPartOfTheOutput(): void
    {
        // "scheduler:test" is excluded by the test configuration
        $this->execute(5);

        $this->assertStringContainsString('scheduler:test', (string) $this->history->findLatest(5)[0]->getOutput());
    }

    public function testOutputIsNotRecordedWithOutputLengthZero(): void
    {
        $store = self::service(ScheduledCommandStore::class);
        $execution = new CommandSchedulerExecution(
            self::bootedKernel(),
            '',
            null,
            self::service(EventDispatcherInterface::class, 'event_dispatcher'),
            self::service(ManagerRegistry::class, 'doctrine'),
            'default',
            $store,
            self::service(ScheduledCommandLocker::class),
            self::service(CommandPolicy::class),
            null,
            new ExecutionHistory($store, 3, 'host', 0),
        );

        $execution->execute(self::findCommand(1, $this->em), 'test');

        $recorded = $this->history->findLatest(1)[0];
        $this->assertNull($recorded->getOutput());
        $this->assertSame('host', $recorded->getHostname());
    }

    public function testOutputLengthMustNotBeNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The output length of the execution history must not be negative.');

        new ExecutionHistory(self::service(ScheduledCommandStore::class), 1, null, -1);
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

        $store = self::service(ScheduledCommandStore::class);
        $store->remove(self::findCommand(1));

        $this->assertSame([], $this->history->findLatest(1));
        $this->assertCount(1, $this->history->findLatest(3));
    }

    /**
     * E.g. the table was not created: the command is still unlocked and the scheduler keeps running.
     */
    public function testFailingHistoryDoesNotLeaveTheCommandLocked(): void
    {
        $store = self::service(ScheduledCommandStore::class);

        $failingHistory = new class($store) extends ExecutionHistory {
            public function record(ScheduledCommandInterface $scheduledCommand, ExecutionResult $result, ExecutionProfile $profile, ?string $output = null): ScheduledCommandExecution
            {
                throw new \RuntimeException('no such table: scheduled_command_execution');
            }
        };

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                \assert(\is_string($level));
                $this->messages[] = $level.': '.$message;
            }
        };

        $execution = new CommandSchedulerExecution(
            self::bootedKernel(),
            '',
            $logger,
            self::service(EventDispatcherInterface::class, 'event_dispatcher'),
            self::service(ManagerRegistry::class, 'doctrine'),
            'default',
            $store,
            self::service(ScheduledCommandLocker::class),
            self::service(CommandPolicy::class),
            null,
            $failingHistory,
        );

        $result = $execution->execute(self::findCommand(1, $this->em), 'test');

        $this->assertTrue($result->isSuccessful());
        $this->em->clear();
        $command = self::findCommand(1, $this->em);
        $this->assertFalse($command->isLocked());
        $this->assertSame(0, $command->getLastReturnCode());
        $this->assertContains('error: ScheduledCommand execution could not be stored in the execution history', $logger->messages);
    }

    public function testLongMessagesAreTruncated(): void
    {
        $command = self::findCommand(1, $this->em);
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

        new ExecutionHistory(self::service(ScheduledCommandStore::class), 0);
    }

    /**
     * A database error while recording closes the entity manager: it is reset, the next command runs.
     */
    public function testEntityManagerClosedByTheHistoryIsReset(): void
    {
        $this->refuseWrites($this->em->getConnection(), 'scheduled_command_execution', 'INSERT');

        $this->execute(1);

        $this->assertTrue($this->em->isOpen());
        $this->em->clear();
        $command = self::findCommand(1, $this->em);
        $this->assertFalse($command->isLocked());
        $this->assertSame(0, $command->getLastReturnCode());
        $this->assertSame([], $this->history->findLatest(1));
    }

    public function testExecutionOfACommandThatIsNotStoredIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Only executions of stored scheduled commands can be recorded.');

        ScheduledCommandExecution::fromResult(new ScheduledCommand(), ExecutionResult::fromExitCode(0), new ExecutionProfile(new \DateTimeImmutable(), new \DateTimeImmutable()));
    }
}
