<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandCreatedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Logs the life cycle of scheduled commands (created, execution started / finished).
 *
 * Ping backs: PingBackSubscriber; monitoring notifications: MonitorNotificationSubscriber.
 */
class SchedulerCommandSubscriber implements EventSubscriberInterface
{
    public function __construct(protected LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SchedulerCommandCreatedEvent::class => ['onScheduledCommandCreated', -10],
            SchedulerCommandPreExecutionEvent::class => ['onScheduledCommandPreExecution', 10],
            SchedulerCommandPostExecutionEvent::class => ['onScheduledCommandPostExecution', 30],
        ];
    }

    public function onScheduledCommandCreated(SchedulerCommandCreatedEvent $event): void
    {
        $this->logger->info('ScheduledCommandCreated', ['name' => $event->getCommand()->getName()]);
    }

    public function onScheduledCommandPreExecution(SchedulerCommandPreExecutionEvent $event): void
    {
        $this->logger->info('ScheduledCommandPreExecution', ['name' => $event->getCommand()->getName()]);
    }

    public function onScheduledCommandPostExecution(SchedulerCommandPostExecutionEvent $event): void
    {
        $this->logger->info('ScheduledCommandPostExecution', [
            'name' => $event->getCommand()->getName(),
            'result' => $event->getResult(),
            'status' => $event->getExecutionResult()?->status->value,
            'runtime' => $event->getRuntime()?->format('%S seconds'),
        ]);
    }

    /**
     * @deprecated since 7.0, use PingBackSubscriber::redactUrl()
     */
    public static function redactUrl(string $url): string
    {
        return PingBackSubscriber::redactUrl($url);
    }
}
