<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Exception\CommandNotAllowedException;
use Symfony\Component\Console\Exception\CommandNotFoundException;

/**
 * Outcome of CommandSchedulerExecution::execute().
 */
final readonly class ExecutionResult
{
    /** Return code stored for commands that could not run or threw an exception. */
    public const int RETURN_CODE_ERROR = -1;

    /** Return code (getReturnCode()) for commands skipped because they are locked (never stored). */
    public const int RETURN_CODE_LOCKED = -2;

    /** Return code (getReturnCode()) for commands skipped because they are no longer due (never stored). */
    public const int RETURN_CODE_SKIPPED = -3;

    /**
     * @param int|null $exitCode the exit code of the command, null if it did not return one
     */
    private function __construct(
        public ExecutionStatus $status,
        public ?int $exitCode = null,
        public ?\Throwable $exception = null,
    ) {
    }

    public static function fromExitCode(int $exitCode): self
    {
        return new self(0 === $exitCode ? ExecutionStatus::Succeeded : ExecutionStatus::Failed, $exitCode);
    }

    public static function locked(): self
    {
        return new self(ExecutionStatus::Locked);
    }

    public static function skipped(): self
    {
        return new self(ExecutionStatus::Skipped);
    }

    public static function fromThrowable(\Throwable $exception): self
    {
        $status = match (true) {
            $exception instanceof CommandNotAllowedException => ExecutionStatus::NotAllowed,
            $exception instanceof CommandNotFoundException => ExecutionStatus::CommandNotFound,
            default => ExecutionStatus::Error,
        };

        return new self($status, null, $exception);
    }

    /**
     * Did the command fail: it ran and failed, threw an exception, is not allowed or not found? Not if it was skipped
     * (locked, no longer due).
     */
    public function hasFailed(): bool
    {
        return !in_array($this->status, [ExecutionStatus::Succeeded, ExecutionStatus::Locked, ExecutionStatus::Skipped], true);
    }

    /**
     * Will the command be retried after this result (ScheduledCommandInterface::getRetries())? The same decision as
     * ScheduledCommandLocker::release(), made before it (the command still has its retry count of this run).
     */
    public function willBeRetried(ScheduledCommandInterface $command): bool
    {
        return $this->status->isRetryable() && $command->getRetryCount() < $command->getRetries();
    }

    public function isSuccessful(): bool
    {
        return ExecutionStatus::Succeeded === $this->status;
    }

    /**
     * Did the command run (it may have failed)?
     */
    public function hasRun(): bool
    {
        return null !== $this->exitCode;
    }

    /**
     * The code stored as "last return code": the exit code, RETURN_CODE_ERROR if the command did not run or threw
     * an exception, RETURN_CODE_LOCKED if it was skipped because it is locked, RETURN_CODE_SKIPPED if it was no
     * longer due.
     */
    public function getReturnCode(): int
    {
        return $this->exitCode ?? match ($this->status) {
            ExecutionStatus::Locked => self::RETURN_CODE_LOCKED,
            ExecutionStatus::Skipped => self::RETURN_CODE_SKIPPED,
            default => self::RETURN_CODE_ERROR,
        };
    }
}
