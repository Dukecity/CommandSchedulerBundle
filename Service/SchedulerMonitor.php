<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Schedule\LockTimeout;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Clock\NativeClock;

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
        private readonly ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * Failed commands, timed out (locked) commands and commands with an invalid schedule (they would never run).
     */
    public function check(): MonitorReport
    {
        $now = $this->clock->now();

        $commands = [];
        foreach ([...$this->store->findFailedCommand(), ...$this->timedOut($now), ...$this->invalidSchedules()] as $command) {
            // a command can be both failed and invalid: report it once
            $commands[spl_object_id($command)] = $command;
        }

        return new MonitorReport(array_values($commands), $now);
    }

    /**
     * Locked (running or crashed) commands whose lock is older than "lock_timeout" (see LockTimeout).
     *
     * @return list<ScheduledCommandInterface>
     */
    private function timedOut(\DateTimeImmutable $now): array
    {
        if (false === $this->lockTimeout) {
            return [];
        }

        $lockTimeout = $this->lockTimeout;

        return array_values(array_filter(
            $this->store->findLockedCommand(),
            static fn (ScheduledCommandInterface $command): bool => LockTimeout::isExpired($command, $lockTimeout, $now)
        ));
    }

    /**
     * Enabled commands whose cron expression is invalid or never matches a date (see CronSchedule::isValid()):
     * scheduler:execute skips them, they would never run.
     *
     * @return list<ScheduledCommandInterface>
     */
    private function invalidSchedules(): array
    {
        return array_values(array_filter(
            $this->store->findAll(false),
            static fn (ScheduledCommandInterface $command): bool => !CronSchedule::isValid($command->getCronExpression())
        ));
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
