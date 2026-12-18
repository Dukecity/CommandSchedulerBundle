<?php

namespace Dukecity\CommandSchedulerBundle\Event;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Symfony\Component\Console\Output\OutputInterface;

class SchedulerCommandPostExecutionEvent extends AbstractSchedulerCommandEvent
{
    /**
     * @param array<string, mixed>|null $profiling
     */
    public function __construct(
        private readonly ScheduledCommandInterface $command,
        private readonly int $result,
        private readonly ?OutputInterface $log = null,
        private readonly ?array $profiling = null,
        private readonly \Exception|\Error|\Throwable|null $exception = null,
        private readonly ?ExecutionResult $executionResult = null)
    {
        parent::__construct($command);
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
     * @return array<string, mixed>|null
     */
    public function getProfiling(): ?array
    {
        return $this->profiling;
    }

    public function getRuntime(): ?\DateInterval
    {
        $runtime = $this->profiling['runtime'] ?? null;

        return $runtime instanceof \DateInterval ? $runtime : null;
    }

    public function getException(): \Exception|\Error|\Throwable|null
    {
        return $this->exception;
    }
}
