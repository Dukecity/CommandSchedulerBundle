<?php

namespace Dukecity\CommandSchedulerBundle\SymfonyScheduler;

/**
 * Sent every minute by the schedule of the option "symfony_scheduler": run the due scheduled commands, like
 * scheduler:execute.
 */
final readonly class RunDueCommandsMessage
{
}
