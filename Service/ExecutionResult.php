<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Exception\CommandNotAllowedException;
use Symfony\Component\Console\Exception\CommandNotFoundException;

/**
 * Outcome of CommandSchedulerExecution::execute().
 */
final readonly class ExecutionResult
{
    /** Return code stored for commands that could not run or threw an exception. */
    public const int RETURN_CODE_ERROR = -1;

    /** Return code of executeCommand() for commands skipped because they are locked (never stored). */
    public const int RETURN_CODE_LOCKED = -2;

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

    public static function fromThrowable(\Throwable $exception): self
    {
        $status = match (true) {
            $exception instanceof CommandNotAllowedException => ExecutionStatus::NotAllowed,
            $exception instanceof CommandNotFoundException => ExecutionStatus::CommandNotFound,
            default => ExecutionStatus::Error,
        };

        return new self($status, null, $exception);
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
     * an exception, RETURN_CODE_LOCKED if it was skipped because it is locked.
     */
    public function getReturnCode(): int
    {
        return $this->exitCode ?? (ExecutionStatus::Locked === $this->status ? self::RETURN_CODE_LOCKED : self::RETURN_CODE_ERROR);
    }
}
