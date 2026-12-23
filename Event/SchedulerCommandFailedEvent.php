<?php

namespace Dukecity\CommandSchedulerBundle\Event;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\MonitorReason;

class SchedulerCommandFailedEvent
{
    /**
     * @param ScheduledCommandInterface[] $failedCommands
     */
    public function __construct(private readonly array $failedCommands = [])
    {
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
            $message .= MonitorReason::describe($command)."\n";
        }

        return $message;
    }
}
