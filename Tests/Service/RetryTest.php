<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\DueCommands;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Retry policy: ScheduledCommandInterface::getRetries() / getRetryDelay().
 */
class RetryTest extends KernelTestCase
{
    use TypedTestHelpers;

    private ScheduledCommandStore $store;
    private MockClock $clock;
    private ScheduledCommandLocker $locker;

    protected function setUp(): void
    {
        self::bootKernel();
        self::service(DatabaseToolCollection::class)->get()->loadFixtures([]);

        $this->store = self::service(ScheduledCommandStore::class);
        $this->clock = new MockClock('2026-06-15 12:00:00');
        $this->locker = new ScheduledCommandLocker($this->store, null, $this->clock);
    }

    private function create(int $retries, int $retryDelay = 300): ScheduledCommandInterface
    {
        $command = new ScheduledCommand()
            ->setName('flaky')
            ->setCommand('about')
            ->setCronExpression('0 6 * * *')
            ->setRetries($retries)
            ->setRetryDelay($retryDelay);
        $this->store->save($command);

        return $command;
    }

    private function runOnce(ScheduledCommandInterface $command, bool $retryable, int $returnCode = 1): ScheduledCommandInterface
    {
        $this->assertNotNull($this->locker->acquire($command));
        $this->locker->release((int) $command->getId(), $returnCode, $retryable);
        $this->store->clear();

        $reloaded = $this->store->findByName('flaky');
        $this->assertNotNull($reloaded);

        return $reloaded;
    }

    public function testRetriesUntilTheyAreUsedUp(): void
    {
        $command = $this->create(2);

        $command = $this->runOnce($command, true);
        $this->assertSame([1, '2026-06-15 12:05:00'], [$command->getRetryCount(), $command->getRetryAt()?->format('Y-m-d H:i:s')]);
        $this->assertSame(1, $command->getLastReturnCode());

        $this->clock->modify('+5 minutes');
        $command = $this->runOnce($command, true);
        $this->assertSame([2, '2026-06-15 12:10:00'], [$command->getRetryCount(), $command->getRetryAt()?->format('Y-m-d H:i:s')]);

        $this->clock->modify('+5 minutes');
        $command = $this->runOnce($command, true);
        $this->assertSame([0, null], [$command->getRetryCount(), $command->getRetryAt()], 'used up: the next failure starts over');
    }

    public function testSuccessResetsTheRetries(): void
    {
        $command = $this->runOnce($this->create(3), true);
        $this->assertSame(1, $command->getRetryCount());

        $command = $this->runOnce($command, false, 0);
        $this->assertSame([0, null, 0], [$command->getRetryCount(), $command->getRetryAt(), $command->getLastReturnCode()]);
    }

    public function testNoRetriesByDefault(): void
    {
        $command = $this->runOnce($this->create(0), true);

        $this->assertNull($command->getRetryAt());
    }

    /**
     * The run that starts clears the pending retry: a crash (lock left behind) does not retry it again.
     */
    public function testStartingARunClearsThePendingRetry(): void
    {
        $command = $this->create(1)->setRetryAt(new \DateTimeImmutable('2026-06-15 11:00:00'));
        $this->store->flush();

        $this->locker->acquire($command);
        $this->store->clear();

        $this->assertNull($this->store->findByName('flaky')?->getRetryAt());
    }

    /**
     * End to end: a failing execution schedules the retry, the command is due again after the delay.
     */
    public function testFailedExecutionIsRetried(): void
    {
        // invalid arguments: ExecutionStatus::Error
        $command = $this->create(1, 60)->setArguments('--no-such-option');
        $this->store->flush();

        $result = self::service(CommandSchedulerExecution::class)->execute($command, 'test');
        $this->assertSame(ExecutionStatus::Error, $result->status);

        $this->store->clear();
        $command = $this->store->findByName('flaky');
        $this->assertNotNull($command);
        $this->assertSame(1, $command->getRetryCount());
        $retryAt = $command->getRetryAt();
        $this->assertNotNull($retryAt);

        $this->assertSame([], new DueCommands($this->store, new MockClock($retryAt->modify('-1 second')))->find());
        $this->assertCount(1, new DueCommands($this->store, new MockClock($retryAt))->find());
    }

    public function testNotFoundCommandIsNotRetried(): void
    {
        $command = $this->create(3)->setCommand('no:such:command');
        $this->store->flush();

        $result = self::service(CommandSchedulerExecution::class)->execute($command, 'test');

        $this->assertSame(ExecutionStatus::CommandNotFound, $result->status);
        $this->store->clear();
        $this->assertNull($this->store->findByName('flaky')?->getRetryAt());
    }

    #[DataProvider('provideStatuses')]
    public function testRetryableStatuses(ExecutionStatus $status, bool $retryable): void
    {
        $this->assertSame($retryable, $status->isRetryable());
    }

    /**
     * @return iterable<array{ExecutionStatus, bool}>
     */
    public static function provideStatuses(): iterable
    {
        foreach (ExecutionStatus::cases() as $status) {
            yield $status->value => [$status, in_array($status, [ExecutionStatus::Failed, ExecutionStatus::Error], true)];
        }
    }
}
