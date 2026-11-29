<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Event;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

class SchedulerCommandPostExecutionEventTest extends TestCase
{
    public function testGetters(): void
    {
        $command = (new ScheduledCommand())->setName('cmd');
        $log = new BufferedOutput();
        $start = new \DateTimeImmutable('2026-01-01 10:00:00');
        $end = new \DateTimeImmutable('2026-01-01 10:00:05');
        $exception = new \RuntimeException('boom');
        $profiling = ['startRun' => $start, 'endRun' => $end, 'runtime' => $start->diff($end)];

        $event = new SchedulerCommandPostExecutionEvent($command, 1, $log, $profiling, $exception);

        $this->assertSame($command, $event->getCommand());
        $this->assertSame(1, $event->getResult());
        $this->assertSame($log, $event->getLog());
        $this->assertSame($profiling, $event->getProfiling());
        $this->assertSame(5, $event->getRuntime()->s);
        $this->assertSame($exception, $event->getException());
    }

    public function testOptionalValues(): void
    {
        $event = new SchedulerCommandPostExecutionEvent(new ScheduledCommand(), 0);

        $this->assertNull($event->getLog());
        $this->assertNull($event->getProfiling());
        $this->assertNull($event->getRuntime());
        $this->assertNull($event->getException());
    }
}
