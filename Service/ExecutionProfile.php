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
}
