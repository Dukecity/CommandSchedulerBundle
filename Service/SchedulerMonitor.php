<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Schedule\LockTimeout;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The health check of the scheduled commands, shared by scheduler:monitor and the /monitor endpoint.
 */
final class SchedulerMonitor
{
    /**
     * Without "lock_timeout" a lock older than this (seconds) is reported: the command was most likely left locked by
     * a crash (kill -9, out of memory, fatal error) and would never run again.
     */
    public const int DEFAULT_STALE_LOCK = 86400;

    /**
     * @param int|false $lockTimeout option "lock_timeout": seconds after which a running (locked) command counts as
     *                               failed, false: DEFAULT_STALE_LOCK
     */
    public function __construct(
        private readonly ScheduledCommandStore $store,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly int|false $lockTimeout = false,
    ) {
    }

    /**
     * Failed commands, timed out (locked) commands and commands with an invalid schedule (they would never run).
     * A command that matches several of them is reported once, with the most urgent reason: lock timeout, invalid
     * schedule, failed. A running command whose last run failed is reported as failed, not as timed out.
     */
    public function check(): MonitorReport
    {
        $now = $this->store->now();
        $lockTimeout = false === $this->lockTimeout ? self::DEFAULT_STALE_LOCK : $this->lockTimeout;

        $timedOut = array_filter(
            $this->store->findLockedCommand(),
            static fn (ScheduledCommandInterface $command): bool => LockTimeout::isExpired($command, $lockTimeout, $now)
        );

        $commands = [];
        $reasons = [];
        foreach ([
            MonitorReason::Failed->value => $this->store->findFailedCommand(),
            MonitorReason::InvalidSchedule->value => $this->store->findInvalidScheduleCommands(),
            MonitorReason::LockTimeout->value => $timedOut,
        ] as $reason => $found) {
            foreach ($found as $command) {
                // the same entity (identity map) can be found several times: the later, more urgent reason wins
                $commands[spl_object_id($command)] = $command;
                $reasons[(int) $command->getId()] = MonitorReason::from($reason);
            }
        }

        return new MonitorReport(array_values($commands), $now, $reasons);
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
            $this->eventDispatcher->dispatch(new SchedulerCommandFailedEvent($report->failedCommands, $report->reasons));

            return true;
        }

        if ($notifyIfHealthy) {
            $this->eventDispatcher->dispatch(new SchedulerCommandMonitorOkEvent());

            return true;
        }

        return false;
    }
}
