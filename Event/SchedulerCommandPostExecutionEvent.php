<?php

namespace Dukecity\CommandSchedulerBundle\Event;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ExecutionProfile;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Symfony\Component\Console\Output\OutputInterface;

class SchedulerCommandPostExecutionEvent extends AbstractSchedulerCommandEvent
{
    public function __construct(
        ScheduledCommandInterface $command,
        private readonly int $result,
        private readonly ?OutputInterface $log = null,
        private readonly ?ExecutionProfile $profile = null,
        private readonly \Exception|\Error|\Throwable|null $exception = null,
        private readonly ?ExecutionResult $executionResult = null,
        private readonly ?string $output = null)
    {
        parent::__construct($command);
    }

    /**
     * The end of the output (option "execution_history.output_length"), null if it is not kept.
     */
    public function getOutput(): ?string
    {
        return $this->output;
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

    public function getRuntime(): ?\DateInterval
    {
        return $this->profile?->getRuntime();
    }

    /**
     * The runtime in seconds, see ExecutionProfile::getDuration().
     */
    public function getDuration(): ?float
    {
        return $this->profile?->getDuration();
    }

    public function getException(): \Exception|\Error|\Throwable|null
    {
        return $this->exception;
    }
}
