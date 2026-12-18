<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Schedule;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Schedule\LockTimeout;
use PHPUnit\Framework\TestCase;

class LockTimeoutTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 12:00:00');
    }

    private function locked(?string $lastExecution): ScheduledCommand
    {
        $command = new ScheduledCommand()->setLocked(true);

        if (null !== $lastExecution) {
            $command->setLastExecution(new \DateTimeImmutable($lastExecution));
        }

        return $command;
    }

    public function testNotLockedNeverExpires(): void
    {
        $command = $this->locked('2026-06-14 12:00:00')->setLocked(false);

        $this->assertFalse(LockTimeout::isExpired($command, 60, $this->now));
    }

    public function testWithoutTimeoutNeverExpires(): void
    {
        $this->assertFalse(LockTimeout::isExpired($this->locked('2026-06-14 12:00:00'), false, $this->now));
        $this->assertFalse(LockTimeout::isExpired($this->locked(null), false, $this->now));
    }

    public function testExpiresAfterTheTimeout(): void
    {
        $this->assertFalse(LockTimeout::isExpired($this->locked('2026-06-15 11:59:00'), 60, $this->now), 'exactly the timeout');
        $this->assertTrue(LockTimeout::isExpired($this->locked('2026-06-15 11:58:59'), 60, $this->now));
        $this->assertFalse(LockTimeout::isExpired($this->locked('2026-06-15 11:59:30'), 60, $this->now));
    }

    public function testUnknownStartIsExpired(): void
    {
        $this->assertTrue(LockTimeout::isExpired($this->locked(null), 60, $this->now));
    }
}
