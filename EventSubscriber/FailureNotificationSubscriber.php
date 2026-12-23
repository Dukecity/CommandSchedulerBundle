<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Notification\CommandFailedNotification;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;

/**
 * Option "failure_notification": a notification right after a scheduled command failed, not only on the next
 * scheduler:monitor.
 *
 * Not for a failed run that is retried (only the last retry is reported), nor for a command that did not run because
 * it is locked or no longer due. A failing notifier is logged, it never stops the scheduler.
 */
class FailureNotificationSubscriber implements EventSubscriberInterface
{
    /**
     * @param list<string> $recipients e-mail addresses (none: only the chat / push channels)
     * @param list<string> $channels   notifier channels, e.g. "email", "chat/slack"; none: the channel policy of the
     *                                 notifier for the importance "high"
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?NotifierInterface $notifier,
        private readonly array $recipients = [],
        private readonly array $channels = ['email'],
        private readonly string $subject = 'Scheduled command "{name}" failed',
        private readonly ?string $hostname = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [SchedulerCommandPostExecutionEvent::class => ['onPostExecution', 0]];
    }

    public function onPostExecution(SchedulerCommandPostExecutionEvent $event): void
    {
        $result = $event->getExecutionResult();
        $command = $event->getCommand();

        if (null === $result || !$result->hasFailed() || $result->willBeRetried($command)) {
            return;
        }

        if (null === $this->notifier) {
            $this->logger->warning('Failure notification not sent: the notifier is not configured (framework.notifier)', ['name' => $command->getName()]);

            return;
        }

        $notification = new CommandFailedNotification(
            $command,
            $result,
            $this->subject,
            $event->getOutput(),
            $event->getDuration(),
            $this->hostname ?? (gethostname() ?: null),
        );

        if ([] !== $this->channels) {
            $notification->channels($this->channels);
        }

        try {
            $this->notifier->send($notification, ...array_map(
                static fn (string $email): Recipient => new Recipient($email),
                $this->recipients
            ));
        } catch (\Throwable $e) {
            $this->logger->error('Failure notification could not be sent', [
                'name' => $command->getName(),
                'message' => $e->getMessage(),
            ]);
        }
    }
}
