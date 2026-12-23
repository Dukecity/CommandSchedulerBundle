<?php

namespace Dukecity\CommandSchedulerBundle\Service;

enum ExecutionStatus: string
{
    /** The command ran and returned 0. */
    case Succeeded = 'succeeded';

    /** The command ran and returned another exit code. */
    case Failed = 'failed';

    /** Not run: locked by another process (e.g. still running, or a scheduler on another host). */
    case Locked = 'locked';

    /**
     * Not run: no longer due when its turn came (disabled, rescheduled, removed or run by another scheduler since
     * scheduler:execute selected it).
     */
    case Skipped = 'skipped';

    /** Not run: not allowed by the CommandPolicy. */
    case NotAllowed = 'not_allowed';

    /** Not run: no console command with this name. */
    case CommandNotFound = 'command_not_found';

    /** The command threw an exception, or its arguments are invalid. */
    case Error = 'error';

    /**
     * Can a retry fix it (ScheduledCommandInterface::getRetries())? A failed run or an exception (also a timeout)
     * may be temporary; a command that is not allowed or not found fails again.
     */
    public function isRetryable(): bool
    {
        return self::Failed === $this || self::Error === $this;
    }
}
