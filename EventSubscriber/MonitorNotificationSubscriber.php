<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Notification\CronMonitorNotification;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;

/**
 * Sends the result of scheduler:monitor to the "monitor_mail" recipients (symfony/notifier is optional).
 */
class MonitorNotificationSubscriber implements EventSubscriberInterface
{
    /**
     * @param string[] $recipients option "monitor_mail"
     * @param string   $subject    option "monitor_mail_subject"
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?NotifierInterface $notifier = null,
        private readonly array $recipients = [],
        private readonly string $subject = 'CronMonitor:',
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SchedulerCommandFailedEvent::class => ['onScheduledCommandFailed', 20],
            SchedulerCommandMonitorOkEvent::class => ['onScheduledCommandMonitorOk', 20],
        ];
    }

    public function onScheduledCommandFailed(SchedulerCommandFailedEvent $event): void
    {
        $this->notify(new CronMonitorNotification($event->getFailedCommands(), $this->subject, $event->getReasons()));

        $this->logger->warning('SchedulerCommandFailedEvent', ['details' => $event->getMessage()]);
    }

    /**
     * Option "send_ok": no command failed.
     */
    public function onScheduledCommandMonitorOk(SchedulerCommandMonitorOkEvent $event): void
    {
        $this->notify(new CronMonitorNotification([], $this->subject));

        $this->logger->info('SchedulerCommandMonitorOkEvent', ['details' => $event->getMessage()]);
    }

    private function notify(CronMonitorNotification $notification): void
    {
        if (null === $this->notifier) {
            return;
        }

        $this->notifier->send($notification, ...array_map(
            static fn (string $email): Recipient => new Recipient($email),
            $this->recipients
        ));
    }
}
