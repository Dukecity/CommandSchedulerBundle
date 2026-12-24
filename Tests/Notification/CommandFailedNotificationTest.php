<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Notification;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Notification\CommandFailedNotification;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Recipient\NoRecipient;
use Symfony\Component\Notifier\Recipient\Recipient;

class CommandFailedNotificationTest extends TestCase
{
    public function testException(): void
    {
        $command = new ScheduledCommand()->setName('report')->setCommand('app:report');
        $notification = new CommandFailedNotification($command, ExecutionResult::fromThrowable(new \RuntimeException('database gone')), 'failed: {name}', null, null, 'web1');

        $this->assertSame('failed: report', $notification->getSubject());
        $this->assertSame($command, $notification->getScheduledCommand());
        $this->assertSame('error', $notification->getResult()->status->value);
        $this->assertSame(
            "The scheduled command \"report\" failed.\n\nCommand:     app:report\nStatus:      error\nReturn code: -1\nError:       database gone\nHost:        web1",
            $notification->getContent()
        );

        $chat = $notification->asChatMessage(new NoRecipient());
        $this->assertNotNull($chat);
        $this->assertSame('[CommandScheduler] "report" failed: error, return code -1 (database gone) on web1', $chat->getSubject());

        $email = $notification->asEmailMessage(new Recipient('ops@example.com'));
        $this->assertNotNull($email);
    }

    /**
     * Notifications leave the host (mail, chat): no credentials.
     */
    public function testCredentialsAreMasked(): void
    {
        $command = new ScheduledCommand()->setName('report')->setCommand('app:report')->setArguments('--token=s3cret --limit=5');
        $notification = new CommandFailedNotification($command, ExecutionResult::fromThrowable(new \RuntimeException('no connection to mysql://app:s3cret@db')), '{name}');

        $this->assertStringContainsString('app:report --token=*** --limit=5', $notification->getContent());
        $this->assertStringContainsString('mysql://***@db', $notification->getContent());
        $this->assertStringNotContainsString('s3cret', $notification->getContent().$notification->asChatMessage(new NoRecipient())?->getSubject());
    }

    public function testFailedRunWithoutHost(): void
    {
        $notification = new CommandFailedNotification(new ScheduledCommand()->setName('report')->setCommand('app:report'), ExecutionResult::fromExitCode(2), '{name}');

        $chat = $notification->asChatMessage(new NoRecipient());
        $this->assertSame('[CommandScheduler] "report" failed: failed, return code 2', $chat?->getSubject());
        $this->assertStringNotContainsString('Host', $notification->getContent());
    }
}
