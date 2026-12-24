<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Service\RetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RetryPolicyTest extends TestCase
{
    public function testOfReadsTheCommand(): void
    {
        $command = new ScheduledCommand()->setRetries(3)->setRetryDelay(90)->setRetryCount(2);

        $this->assertEquals(new RetryPolicy(3, 90, 2), RetryPolicy::of($command));
    }

    /**
     * @return iterable<string, array{int, int, bool, bool}>
     */
    public static function decisions(): iterable
    {
        yield 'no retries' => [0, 0, true, false];
        yield 'first retry' => [2, 0, true, true];
        yield 'last retry' => [2, 1, true, true];
        yield 'retries used up' => [2, 2, true, false];
        yield 'count above retries (retries lowered)' => [2, 5, true, false];
        yield 'not retryable' => [2, 0, false, false];
    }

    #[DataProvider('decisions')]
    public function testWillRetry(int $retries, int $count, bool $retryable, bool $expected): void
    {
        $this->assertSame($expected, new RetryPolicy($retries, 60, $count)->willRetry($retryable));
    }

    public function testNextRetryAt(): void
    {
        $failedAt = new \DateTimeImmutable('2026-12-24 10:00:00');

        $this->assertEquals(new \DateTimeImmutable('2026-12-24 10:01:30'), new RetryPolicy(1, 90, 0)->nextRetryAt($failedAt));
    }
}
