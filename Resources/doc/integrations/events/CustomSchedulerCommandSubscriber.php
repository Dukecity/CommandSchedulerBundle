<?php

/** @noinspection ALL */
namespace App\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandCreatedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Example to subscribe to the events of the Dukecity\CommandSchedulerBundle.
 *
 * The bundle's own subscribers keep running next to it (logging, ping backs, monitoring notifications).
 */
class CustomSchedulerCommandSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SchedulerCommandCreatedEvent::class => ['onScheduledCommandCreated', -10],
            SchedulerCommandFailedEvent::class => ['onScheduledCommandFailed', 20],
            SchedulerCommandPreExecutionEvent::class => ['onScheduledCommandPreExecution', 10],
            SchedulerCommandPostExecutionEvent::class => ['onScheduledCommandPostExecution', 30],
        ];
    }

    public function onScheduledCommandCreated(SchedulerCommandCreatedEvent $event): void
    {
        $this->logger->info('CustomScheduledCommandCreated', ['name' => $event->getCommand()->getName()]);
    }

    public function onScheduledCommandFailed(SchedulerCommandFailedEvent $event): void
    {
        $this->logger->warning('CustomSchedulerCommandFailedEvent', ['details' => $event->getMessage()]);
    }

    public function onScheduledCommandPreExecution(SchedulerCommandPreExecutionEvent $event): void
    {
        $this->logger->info('CustomScheduledCommandPreExecution', ['name' => $event->getCommand()->getName()]);
    }

    public function onScheduledCommandPostExecution(SchedulerCommandPostExecutionEvent $event): void
    {
        $result = $event->getExecutionResult();

        $this->logger->info('CustomScheduledCommandPostExecution', [
            'name' => $event->getCommand()->getName(),
            'status' => $result?->status->value, // succeeded, failed, locked, not_allowed, command_not_found, error
            'returnCode' => $event->getResult(),
            'runtime' => $event->getRuntime()?->format('%S seconds'),
        ]);

        if (ExecutionStatus::NotAllowed === $result?->status) {
            $this->logger->alert('A scheduled command is not allowed any more', ['name' => $event->getCommand()->getName()]);
        }
    }
}
