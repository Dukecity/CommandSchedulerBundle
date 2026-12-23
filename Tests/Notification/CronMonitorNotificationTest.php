<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Notification;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Notification\CronMonitorNotification;
use Dukecity\CommandSchedulerBundle\Service\MonitorReason;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;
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

    /**
     * The subject was passed to sprintf(): "Cron 100%" threw a ValueError and no notification was sent.
     */
    public function testSubjectWithPercentSign(): void
    {
        $this->assertSame('Cron 100% ok', CronMonitorNotification::formatSubject('Cron 100% ok'));
        $this->assertSame('Cron 50%', CronMonitorNotification::formatSubject('Cron 50%%'));
        $this->assertSame('no placeholders', CronMonitorNotification::formatSubject('no placeholders'));
        $this->assertStringEndsWith(' %s %d', CronMonitorNotification::formatSubject('%s %s %s %d'), 'only two placeholders are filled');
        $this->assertStringStartsWith((string) gethostname().' 1%', CronMonitorNotification::formatSubject('%s 1% %s'));
    }

    public function testOkNotification(): void
    {
        $notification = new CronMonitorNotification([], 'monitoring %s, %s');

        $this->assertTrue($notification->isOk());
        $this->assertSame(Notification::IMPORTANCE_LOW, $notification->getImportance());
        $this->assertStringContainsString('No errors found', $notification->getContent());
        $this->assertStringContainsString('No errors found', (string) $notification->asChatMessage(new Recipient('a@example.com'))?->getSubject());
    }

    public function testFailedNotification(): void
    {
        $command = (new ScheduledCommand())->setName('never-run')->setCronExpression('@daily')->setLastReturnCode(-1);

        $notification = new CronMonitorNotification([$command], 'monitoring %s, %s');

        $this->assertFalse($notification->isOk());
        $this->assertSame(Notification::IMPORTANCE_MEDIUM, $notification->getImportance());
        // a command that never ran has no last execution: must not crash
        $this->assertStringContainsString('never-run: failed, last return code: -1', $notification->getContent());
        $this->assertStringContainsString('last execution: never', $notification->getContent());
    }

    /**
     * Each command says why it is reported, e.g. an invalid schedule (it never runs, its last run may have succeeded).
     */
    public function testReasons(): void
    {
        $notification = new CronMonitorNotification([
            (new ScheduledCommand())->setName('failing')->setCronExpression('@daily')->setLastReturnCode(1),
            (new ScheduledCommand())->setName('hanging')->setCronExpression('@daily')->setLocked(true)->setLastReturnCode(0),
            (new ScheduledCommand())->setName('february-30th')->setCronExpression('0 0 30 2 *')->setLastReturnCode(0),
        ], 'monitoring %s, %s');

        $content = $notification->getContent();
        $this->assertStringContainsString('failing: failed, last return code: 1', $content);
        $this->assertStringContainsString('hanging: lock timed out, last return code: 0', $content);
        $this->assertStringContainsString('february-30th: invalid schedule, last return code: 0', $content);
    }

    /**
     * The reasons of the monitor win over the guess from the command state.
     */
    public function testReasonsOfTheMonitor(): void
    {
        $command = (new ScheduledCommand())->setName('hanging')->setCronExpression('@daily')->setLocked(true)->setLastReturnCode(1);
        $id = new \ReflectionProperty($command, 'id');
        $id->setValue($command, 7);

        $this->assertStringContainsString('hanging: failed', new CronMonitorNotification([$command], 's')->getContent(), 'guess: may simply be running');
        $this->assertStringContainsString('hanging: lock timed out', new CronMonitorNotification([$command], 's', [7 => MonitorReason::LockTimeout])->getContent());
    }

    public function testFailedChatMessageListsCommandNames(): void
    {
        $notification = new CronMonitorNotification([
            (new ScheduledCommand())->setName('first')->setCronExpression('@daily'),
            (new ScheduledCommand())->setName('second')->setCronExpression('0 0 30 2 *'),
        ], 'monitoring %s, %s');

        $message = $notification->asChatMessage(new Recipient('a@example.com'))?->getSubject();

        $this->assertSame('[CronMonitoring] The following commands need to be checked: first (failed), second (invalid schedule)', $message);
    }

    public function testEmailMessage(): void
    {
        if (!class_exists(\Twig\Extra\CssInliner\CssInlinerExtension::class) || !class_exists(\Twig\Extra\Inky\InkyExtension::class)) {
            self::markTestSkipped('Notification emails need twig/cssinliner-extra and twig/inky-extra (installed in apps using the email channel).');
        }

        $notification = new CronMonitorNotification([(new ScheduledCommand())->setName('broken')], 'monitoring %s, %s');

        $email = $notification->asEmailMessage(new Recipient('admin@example.com'))?->getMessage();

        $this->assertInstanceOf(Email::class, $email);
        $this->assertStringStartsWith('monitoring ', (string) $email->getSubject());
        $this->assertSame('admin@example.com', $email->getTo()[0]->getAddress());
    }
}
