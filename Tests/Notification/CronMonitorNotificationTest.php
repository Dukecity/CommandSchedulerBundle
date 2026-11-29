<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Notification;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Notification\CronMonitorNotification;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\Recipient;

class CronMonitorNotificationTest extends TestCase
{
    public function testSubjectPlaceholders(): void
    {
        $notification = new CronMonitorNotification([], 'monitoring %s, %s');

        $this->assertMatchesRegularExpression(
            '/^monitoring '.preg_quote((string) gethostname(), '/').', \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $notification->getSubject()
        );
    }

    public function testOkNotification(): void
    {
        $notification = new CronMonitorNotification([], 'monitoring %s, %s');

        $this->assertTrue($notification->isOk());
        $this->assertSame(Notification::IMPORTANCE_LOW, $notification->getImportance());
        $this->assertStringContainsString('No errors found', $notification->getContent());
        $this->assertStringContainsString('No errors found', $notification->asChatMessage(new Recipient('a@example.com'))->getSubject());
    }

    public function testFailedNotification(): void
    {
        $command = (new ScheduledCommand())->setName('never-run')->setLastReturnCode(-1);

        $notification = new CronMonitorNotification([$command], 'monitoring %s, %s');

        $this->assertFalse($notification->isOk());
        $this->assertSame(Notification::IMPORTANCE_MEDIUM, $notification->getImportance());
        // a command that never ran has no last execution: must not crash
        $this->assertStringContainsString('never-run: returncode -1', $notification->getContent());
        $this->assertStringContainsString('last execution: never', $notification->getContent());
    }

    public function testFailedChatMessageListsCommandNames(): void
    {
        $notification = new CronMonitorNotification([
            (new ScheduledCommand())->setName('first'),
            (new ScheduledCommand())->setName('second'),
        ], 'monitoring %s, %s');

        $message = $notification->asChatMessage(new Recipient('a@example.com'))->getSubject();

        $this->assertStringContainsString('The following commands need to be checked', $message);
        $this->assertStringContainsString('first, second', $message);
    }

    public function testEmailMessage(): void
    {
        if (!class_exists(\Twig\Extra\CssInliner\CssInlinerExtension::class) || !class_exists(\Twig\Extra\Inky\InkyExtension::class)) {
            self::markTestSkipped('Notification emails need twig/cssinliner-extra and twig/inky-extra (installed in apps using the email channel).');
        }

        $notification = new CronMonitorNotification([(new ScheduledCommand())->setName('broken')], 'monitoring %s, %s');

        $email = $notification->asEmailMessage(new Recipient('admin@example.com'))->getMessage();

        $this->assertStringStartsWith('monitoring ', $email->getSubject());
        $this->assertSame('admin@example.com', $email->getTo()[0]->getAddress());
    }
}
