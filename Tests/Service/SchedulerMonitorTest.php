<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\MonitorReason;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

class SchedulerMonitorTest extends KernelTestCase
{
    use TypedTestHelpers;

    private EntityManagerInterface $em;
    private ScheduledCommandStore $store;

    /** @var list<object> */
    private array $events = [];
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        self::bootKernel();
        self::service(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        $this->em = self::entityManager();
        $this->store = self::service(ScheduledCommandStore::class);

        // fixture 2 is locked since the day before yesterday: a recent lock, unless a test needs an old one
        self::findCommand(2, $this->em)->setLastExecution(new \DateTimeImmutable('-1 hour'));
        $this->em->flush();

        $this->dispatcher = new EventDispatcher();
        foreach ([SchedulerCommandFailedEvent::class, SchedulerCommandMonitorOkEvent::class] as $eventClass) {
            $this->dispatcher->addListener($eventClass, function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    /**
     * Fixtures: command 4 failed (return code != 0), command 2 is locked.
     */
    public function testReportListsFailedAndTimedOutCommands(): void
    {
        $two = self::findCommand(2, $this->em);
        $two->setLastExecution(new \DateTimeImmutable('-1 hour'));
        $this->em->flush();

        $report = new SchedulerMonitor($this->store, $this->dispatcher, 300)->check();

        $this->assertFalse($report->isHealthy());
        $this->assertCount(2, $report);
        $this->assertEqualsCanonicalizing([2, 4], array_map(static fn ($command) => $command->getId(), $report->failedCommands));
    }

    /**
     * Without "lock_timeout" a running (locked) command is not a failure, unless it is locked for longer than a day:
     * most likely left locked by a crash, it would never run again and nobody would notice.
     */
    public function testWithoutLockTimeoutOnlyStaleLocksAreReported(): void
    {
        $monitor = new SchedulerMonitor($this->store, $this->dispatcher);
        $two = self::findCommand(2, $this->em);

        $two->setLastExecution(new \DateTimeImmutable('-1 hour'));
        $this->em->flush();
        $this->assertSame([4], array_map(static fn ($command) => $command->getId(), $monitor->check()->failedCommands));

        $two->setLastExecution(new \DateTimeImmutable(sprintf('-%d seconds', SchedulerMonitor::DEFAULT_STALE_LOCK + 60)));
        $this->em->flush();
        $report = $monitor->check();
        $this->assertEqualsCanonicalizing([2, 4], array_map(static fn ($command) => $command->getId(), $report->failedCommands));
        $this->assertSame(MonitorReason::LockTimeout, $report->reasonOf($two));
    }

    /**
     * A command that is running right now and whose previous run failed is reported as failed: it was reported as
     * "lock timed out" (guessed from "locked"), although its lock is a few seconds old.
     */
    public function testRunningCommandWhosePreviousRunFailedIsReportedAsFailed(): void
    {
        $one = self::findCommand(1, $this->em);
        $one->setLocked(true)->setLastReturnCode(1)->setLastExecution(new \DateTimeImmutable('-1 second'));
        $two = self::findCommand(2, $this->em);
        $two->setLastExecution(new \DateTimeImmutable('-1 hour'))->setLastReturnCode(1);
        $this->em->flush();

        $monitor = new SchedulerMonitor($this->store, $this->dispatcher, 300);
        $report = $monitor->check();

        $this->assertSame(MonitorReason::Failed, $report->reasonOf($one));
        // timed out and failed: the lock timeout is the more urgent reason
        $this->assertSame(MonitorReason::LockTimeout, $report->reasonOf($two));
        $this->assertSame(MonitorReason::Failed, $report->reasonOf(self::findCommand(4, $this->em)));

        // the reasons reach the event (notification, log)
        $monitor->notify($report);
        $event = $this->firstEvent();
        $this->assertInstanceOf(SchedulerCommandFailedEvent::class, $event);
        $this->assertSame(MonitorReason::Failed, $event->getReason($one));
        $this->assertStringContainsString('CommandTestOne: failed', $event->getMessage());
        $this->assertStringContainsString('CommandTestTwo: lock timed out', $event->getMessage());
    }

    public function testNotifyDispatchesTheFailedEvent(): void
    {
        $monitor = new SchedulerMonitor($this->store, $this->dispatcher);

        $this->assertTrue($monitor->notify($monitor->check()));
        $this->assertCount(1, $this->events);
        $this->assertInstanceOf(SchedulerCommandFailedEvent::class, $this->events[0]);
        $this->assertCount(1, $this->events[0]->getFailedCommands());
    }

    public function testHealthyReport(): void
    {
        self::findCommand(4, $this->em)->setLastReturnCode(0);
        $this->em->flush();
        $monitor = new SchedulerMonitor($this->store, $this->dispatcher);

        $report = $monitor->check();
        $this->assertTrue($report->isHealthy());
        $this->assertCount(0, $report);

        // option "send_ok"
        $this->assertFalse($monitor->notify($report));
        $this->assertCount(0, $this->events);
        $this->assertTrue($monitor->notify($report, true));
        $this->assertInstanceOf(SchedulerCommandMonitorOkEvent::class, $this->firstEvent());
    }

    /**
     * The first dispatched event (a method: phpstan keeps the narrowed type of the property otherwise).
     */
    private function firstEvent(): ?object
    {
        return $this->events[0] ?? null;
    }

    /**
     * A command with an invalid schedule is skipped by scheduler:execute forever: the monitor reports it.
     */
    public function testInvalidScheduleIsReported(): void
    {
        // 1: never matches, 4: failed and never matches (reported once), 3: disabled (ignored)
        $this->em->getConnection()->executeStatement("UPDATE scheduled_command SET cron_expression = '0 0 30 2 *' WHERE id IN (1, 3, 4)");

        $report = new SchedulerMonitor($this->store, $this->dispatcher)->check();

        $this->assertEqualsCanonicalizing([1, 4], array_map(static fn ($command) => $command->getId(), $report->failedCommands));
    }

    /**
     * The lock timeout and the time of the report come from the clock.
     */
    public function testLockTimeoutUsesTheClock(): void
    {
        self::findCommand(2, $this->em)->setLastExecution(new \DateTimeImmutable('2026-01-01 10:00:00'));
        $this->em->flush();

        $clock = new MockClock('2026-01-01 10:04:59');
        $monitor = new SchedulerMonitor($this->store, $this->dispatcher, 300, $clock);

        $report = $monitor->check();
        $this->assertSame([4], array_map(static fn ($command) => $command->getId(), $report->failedCommands), 'locked for less than 300 s');
        $this->assertEquals($clock->now(), $report->checkedAt);

        $clock->sleep(2);
        $this->assertEqualsCanonicalizing([2, 4], array_map(static fn ($command) => $command->getId(), $monitor->check()->failedCommands));
    }

    /**
     * The timeout of a command wins over "lock_timeout", in both directions.
     */
    public function testTimeoutOfTheCommandWinsOverTheLockTimeout(): void
    {
        // command 2 is locked: running for 10 minutes
        self::findCommand(2, $this->em)->setLastExecution(new \DateTimeImmutable('2026-01-01 10:00:00'));
        $this->em->flush();
        $clock = new MockClock('2026-01-01 10:10:00');

        $ids = fn (SchedulerMonitor $monitor): array => array_map(static fn ($command) => $command->getId(), $monitor->check()->failedCommands);

        // lock_timeout 1 hour, but the command may run 5 minutes
        self::findCommand(2, $this->em)->setTimeout(300);
        $this->em->flush();
        $this->assertEqualsCanonicalizing([2, 4], $ids(new SchedulerMonitor($this->store, $this->dispatcher, 3600, $clock)));

        // lock_timeout 5 minutes, but the command may run 1 hour
        self::findCommand(2, $this->em)->setTimeout(3600);
        $this->em->flush();
        $this->assertSame([4], $ids(new SchedulerMonitor($this->store, $this->dispatcher, 300, $clock)));
    }
}
