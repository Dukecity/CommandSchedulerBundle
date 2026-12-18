<?php

namespace Dukecity\CommandSchedulerBundle\Service;

/**
 * Outcome of ScheduledCommandLocker::unlock().
 */
enum UnlockResult
{
    case Unlocked;

    /** The command was not locked: nothing changed. */
    case NotLocked;

    /** The command is locked, but the lock timeout has not run out yet (it may still be running): nothing changed. */
    case NotExpired;
}
