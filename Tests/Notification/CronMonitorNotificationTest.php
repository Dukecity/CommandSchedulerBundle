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
}
