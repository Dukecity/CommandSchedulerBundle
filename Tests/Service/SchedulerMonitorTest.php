<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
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
     * Without "lock_timeout" a running (locked) command is not a failure.
     */
    public function testWithoutLockTimeoutLockedCommandsAreIgnored(): void
    {
        $report = new SchedulerMonitor($this->store, $this->dispatcher)->check();

        $this->assertSame([4], array_map(static fn ($command) => $command->getId(), $report->failedCommands));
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
}
