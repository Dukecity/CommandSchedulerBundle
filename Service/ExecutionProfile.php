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
     * The former profiling array of SchedulerCommandPostExecutionEvent.
     *
     * @return array{startRun: \DateTimeImmutable, endRun: \DateTimeImmutable, runtime: \DateInterval}
     */
    public function toArray(): array
    {
        return ['startRun' => $this->startRun, 'endRun' => $this->endRun, 'runtime' => $this->getRuntime()];
    }
}
