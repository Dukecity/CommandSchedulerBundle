<?php

namespace Dukecity\CommandSchedulerBundle\Event;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\MonitorReason;

class SchedulerCommandFailedEvent
{
    /**
     * @param ScheduledCommandInterface[] $failedCommands
     * @param array<int, MonitorReason>   $reasons        why each command is reported, by command id (MonitorReport)
     */
    public function __construct(
        private readonly array $failedCommands = [],
        private readonly array $reasons = [],
    ) {
    }

    /**
     * @return array<int, MonitorReason>
     */
    public function getReasons(): array
    {
        return $this->reasons;
    }

    /**
     * Why the command is reported (falls back to a guess, see MonitorReason::of()).
     */
    public function getReason(ScheduledCommandInterface $command): MonitorReason
    {
        return $this->reasons[$command->getId() ?? -1] ?? MonitorReason::of($command);
    }

    /**
     * @return ScheduledCommandInterface[]
     */
    public function getFailedCommands(): array
    {
        return $this->failedCommands;
    }

    public function getMessage(): string
    {
        $message = '';
        foreach ($this->failedCommands as $command) {
            $message .= MonitorReason::describe($command, $this->getReason($command))."\n";
        }

        return $message;
    }
}
