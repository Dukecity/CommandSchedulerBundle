<?php

namespace Dukecity\CommandSchedulerBundle\Tests\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\EventSubscriber\MonitorNotificationSubscriber;
use Dukecity\CommandSchedulerBundle\Notification\CronMonitorNotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

class MonitorNotificationSubscriberTest extends TestCase
{
    public function testMonitorOkEventSendsOkNotification(): void
    {
        $sent = [];
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('send')
            ->willReturnCallback(static function (Notification $notification, RecipientInterface ...$recipients) use (&$sent): void {
                $sent[] = [$notification, $recipients];
            });

        $subscriber = new MonitorNotificationSubscriber(
            new NullLogger(),
            $notifier,
            ['monitor@example.com'],
            'ok %s, %s',
        );

        $subscriber->onScheduledCommandMonitorOk(new SchedulerCommandMonitorOkEvent());

        $this->assertCount(1, $sent);
        [$notification, $recipients] = $sent[0];
        $this->assertInstanceOf(CronMonitorNotification::class, $notification);
        $this->assertTrue($notification->isOk());
        $this->assertStringStartsWith('ok '.gethostname().', ', $notification->getSubject());
        $this->assertInstanceOf(EmailRecipientInterface::class, $recipients[0]);
        $this->assertSame('monitor@example.com', $recipients[0]->getEmail());
    }

    public function testMonitorOkEventIsSubscribed(): void
    {
        $this->assertArrayHasKey(SchedulerCommandMonitorOkEvent::class, MonitorNotificationSubscriber::getSubscribedEvents());
    }

    public function testFailedEventSendsNotification(): void
    {
        $failed = (new ScheduledCommand())->setName('broken')->setLastReturnCode(1);

        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('send')
            ->with($this->callback(static fn (CronMonitorNotification $n): bool => !$n->isOk()));

        $subscriber = new MonitorNotificationSubscriber(
            new NullLogger(),
            $notifier,
            ['monitor@example.com'],
        );

        $subscriber->onScheduledCommandFailed(new SchedulerCommandFailedEvent([$failed]));
    }

    public function testNotificationsAreOptional(): void
    {
        $subscriber = new MonitorNotificationSubscriber(
            new NullLogger(),
            null,
            ['monitor@example.com'],
        );

        // no notifier configured: nothing is sent, nothing fails
        $subscriber->onScheduledCommandFailed(new SchedulerCommandFailedEvent([]));
        $subscriber->onScheduledCommandMonitorOk(new SchedulerCommandMonitorOkEvent());

        $this->addToAssertionCount(1);
    }
}
