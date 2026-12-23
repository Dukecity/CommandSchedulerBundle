<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Exception\CommandNotAllowedException;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\CommandNotFoundException;

class ExecutionResultTest extends TestCase
{
    public function testSucceeded(): void
    {
        $result = ExecutionResult::fromExitCode(0);

        $this->assertSame(ExecutionStatus::Succeeded, $result->status);
        $this->assertTrue($result->isSuccessful());
        $this->assertTrue($result->hasRun());
        $this->assertSame(0, $result->getReturnCode());
    }

    public function testFailed(): void
    {
        $result = ExecutionResult::fromExitCode(3);

        $this->assertSame(ExecutionStatus::Failed, $result->status);
        $this->assertFalse($result->isSuccessful());
        $this->assertTrue($result->hasRun());
        $this->assertSame(3, $result->getReturnCode());
    }

    public function testLocked(): void
    {
        $result = ExecutionResult::locked();

        $this->assertSame(ExecutionStatus::Locked, $result->status);
        $this->assertFalse($result->hasRun());
        $this->assertSame(ExecutionResult::RETURN_CODE_LOCKED, $result->getReturnCode());
    }

    public function testSkipped(): void
    {
        $result = ExecutionResult::skipped();

        $this->assertSame(ExecutionStatus::Skipped, $result->status);
        $this->assertFalse($result->hasRun());
        $this->assertFalse($result->isSuccessful());
        $this->assertSame(ExecutionResult::RETURN_CODE_SKIPPED, $result->getReturnCode());
    }

    /**
     * @return iterable<string, array{\Throwable, ExecutionStatus}>
     */
    public static function throwableProvider(): iterable
    {
        yield 'not allowed' => [new CommandNotAllowedException('lint:yaml'), ExecutionStatus::NotAllowed];
        yield 'not found' => [new CommandNotFoundException('nope'), ExecutionStatus::CommandNotFound];
        yield 'exception' => [new \RuntimeException('boom'), ExecutionStatus::Error];
        yield 'error' => [new \TypeError('boom'), ExecutionStatus::Error];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('throwableProvider')]
    public function testFromThrowable(\Throwable $exception, ExecutionStatus $status): void
    {
        $result = ExecutionResult::fromThrowable($exception);

        $this->assertSame($status, $result->status);
        $this->assertSame($exception, $result->exception);
        $this->assertFalse($result->hasRun());
        $this->assertSame(ExecutionResult::RETURN_CODE_ERROR, $result->getReturnCode());
    }
}
