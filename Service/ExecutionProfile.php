<?php

namespace Dukecity\CommandSchedulerBundle\Service;

/**
 * When a scheduled command ran and how long it took.
 */
final readonly class ExecutionProfile
{
    public function __construct(
        public \DateTimeImmutable $startRun,
        public \DateTimeImmutable $endRun,
    ) {
    }

    public function getRuntime(): \DateInterval
    {
        return $this->startRun->diff($this->endRun);
    }

    /**
     * The runtime in seconds (with microseconds). Unlike getRuntime()->format('%S'), which is only the seconds part
     * of the interval (2 minutes 5 seconds: "05").
     */
    public function getDuration(): float
    {
        return max(0.0, (float) $this->endRun->format('U.u') - (float) $this->startRun->format('U.u'));
    }
}
