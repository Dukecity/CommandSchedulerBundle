<?php

namespace Dukecity\CommandSchedulerBundle\Tests\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandCreatedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\EventSubscriber\MonitorNotificationSubscriber;
use Dukecity\CommandSchedulerBundle\EventSubscriber\PingBackSubscriber;
use Dukecity\CommandSchedulerBundle\EventSubscriber\SchedulerCommandSubscriber;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class SchedulerCommandSubscriberTest extends KernelTestCase
{
    use TypedTestHelpers;

    public function testLogsTheLifeCycle(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $message, $context];
            }
        };
        $subscriber = new SchedulerCommandSubscriber($logger);
        $command = (new ScheduledCommand())->setName('logged');

        $subscriber->onScheduledCommandCreated(new SchedulerCommandCreatedEvent($command));
        $subscriber->onScheduledCommandPostExecution(new SchedulerCommandPostExecutionEvent(
            $command,
            3,
            executionResult: ExecutionResult::fromExitCode(3),
        ));

        $this->assertSame('ScheduledCommandCreated', $logger->records[0][0]);
        $this->assertSame('ScheduledCommandPostExecution', $logger->records[1][0]);
        $this->assertSame(['name' => 'logged', 'result' => 3, 'status' => 'failed', 'runtime' => null], $logger->records[1][1]);
    }

    /**
     * Each concern is its own subscriber, all of them registered by the bundle.
     */
    public function testSubscribersAreRegistered(): void
    {
        $dispatcher = self::service(EventDispatcherInterface::class, 'event_dispatcher');

        $listenerClasses = static fn (string $event): array => array_map(
            static fn ($listener): string => is_array($listener) && \is_object($listener[0]) ? $listener[0]::class : get_debug_type($listener),
            $dispatcher->getListeners($event)
        );

        $this->assertContains(SchedulerCommandSubscriber::class, $listenerClasses(SchedulerCommandPostExecutionEvent::class));
        $this->assertContains(PingBackSubscriber::class, $listenerClasses(SchedulerCommandPostExecutionEvent::class));
        $this->assertContains(MonitorNotificationSubscriber::class, $listenerClasses(SchedulerCommandFailedEvent::class));
        $this->assertNotContains(SchedulerCommandSubscriber::class, $listenerClasses(SchedulerCommandFailedEvent::class));
    }
}
