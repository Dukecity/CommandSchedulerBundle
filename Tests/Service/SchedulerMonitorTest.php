<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class SchedulerMonitorTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ScheduledCommandStore $store;

    /** @var list<object> */
    private array $events = [];
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        $this->em = $container->get('doctrine')->getManager();
        $this->store = $container->get(ScheduledCommandStore::class);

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
        $two = $this->em->find(ScheduledCommand::class, 2);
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
        $this->em->find(ScheduledCommand::class, 4)->setLastReturnCode(0);
        $this->em->flush();
        $monitor = new SchedulerMonitor($this->store, $this->dispatcher);

        $report = $monitor->check();
        $this->assertTrue($report->isHealthy());
        $this->assertCount(0, $report);

        // option "send_ok"
        $this->assertFalse($monitor->notify($report));
        $this->assertSame([], $this->events);
        $this->assertTrue($monitor->notify($report, true));
        $this->assertInstanceOf(SchedulerCommandMonitorOkEvent::class, $this->events[0]);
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
}
