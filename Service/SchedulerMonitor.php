<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The health check of the scheduled commands, shared by scheduler:monitor and the /monitor endpoint.
 */
final class SchedulerMonitor
{
    /**
     * @param int|false $lockTimeout option "lock_timeout": seconds after which a running (locked) command counts as failed
     */
    public function __construct(
        private readonly ScheduledCommandStore $store,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly int|false $lockTimeout = false,
    ) {
    }

    public function check(): MonitorReport
    {
        return new MonitorReport(
            array_values($this->store->findFailedAndTimeoutCommands($this->lockTimeout)),
            $this->store->now(),
        );
    }

    /**
     * Dispatch the notification events: SchedulerCommandFailedEvent for failed commands, otherwise
     * SchedulerCommandMonitorOkEvent if $notifyIfHealthy (option "send_ok").
     *
     * @return bool whether an event was dispatched
     */
    public function notify(MonitorReport $report, bool $notifyIfHealthy = false): bool
    {
        if (!$report->isHealthy()) {
            $this->eventDispatcher->dispatch(new SchedulerCommandFailedEvent($report->failedCommands));

            return true;
        }

        if ($notifyIfHealthy) {
            $this->eventDispatcher->dispatch(new SchedulerCommandMonitorOkEvent());

            return true;
        }

        return false;
    }
}
