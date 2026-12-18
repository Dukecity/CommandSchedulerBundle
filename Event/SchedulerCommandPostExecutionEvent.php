<?php

namespace Dukecity\CommandSchedulerBundle\Event;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ExecutionProfile;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Symfony\Component\Console\Output\OutputInterface;

class SchedulerCommandPostExecutionEvent extends AbstractSchedulerCommandEvent
{
    private readonly ?ExecutionProfile $profile;

    /**
     * @param ExecutionProfile|array<string, mixed>|null $profiling the array form (startRun, endRun) is deprecated
     */
    public function __construct(
        ScheduledCommandInterface $command,
        private readonly int $result,
        private readonly ?OutputInterface $log = null,
        ExecutionProfile|array|null $profiling = null,
        private readonly \Exception|\Error|\Throwable|null $exception = null,
        private readonly ?ExecutionResult $executionResult = null)
    {
        parent::__construct($command);

        if (is_array($profiling)) {
            $start = $profiling['startRun'] ?? null;
            $end = $profiling['endRun'] ?? null;
            $profiling = $start instanceof \DateTimeImmutable && $end instanceof \DateTimeImmutable ? new ExecutionProfile($start, $end) : null;
        }

        $this->profile = $profiling;
    }

    public function getProfile(): ?ExecutionProfile
    {
        return $this->profile;
    }

    /**
     * Why the command succeeded, failed or did not run (null if the event was created without it).
     */
    public function getExecutionResult(): ?ExecutionResult
    {
        return $this->executionResult;
    }

    /**
     * The return code stored as last return code (the exit code, or -1 if the command did not run / threw an exception).
     */
    public function getResult(): int
    {
        return $this->result;
    }

    public function getLog(): ?OutputInterface
    {
        return $this->log;
    }

    /**
     * @deprecated since 7.0, use getProfile()
     *
     * @return array{startRun: \DateTimeImmutable, endRun: \DateTimeImmutable, runtime: \DateInterval}|null
     */
    public function getProfiling(): ?array
    {
        return $this->profile?->toArray();
    }

    public function getRuntime(): ?\DateInterval
    {
        return $this->profile?->getRuntime();
    }

    public function getException(): \Exception|\Error|\Throwable|null
    {
        return $this->exception;
    }
}
