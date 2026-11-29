<?php

namespace Dukecity\CommandSchedulerBundle\Event;

/**
 * Dispatched by "scheduler:monitor" when no scheduled command failed or timed out
 * and the "send_ok" option is enabled.
 */
class SchedulerCommandMonitorOkEvent
{
    public function getMessage(): string
    {
        return 'No errors found.';
    }
}
