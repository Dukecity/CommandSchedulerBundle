<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\MonitorCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Knp\Bundle\TimeBundle\DateTimeFormatter;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Class MonitorCommandTest.
 */
class MonitorCommandTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    /**
     * Test scheduler:execute without option.
     */
    public function testExecuteWithError(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(MonitorCommand::class, ['--dump' => true])->getDisplay();

        // One command is locked in fixture (2), another have a -1 return code as lastReturn (4)
        $this->assertMatchesRegularExpression('/CommandTestTwo\s*│\s*lock timed out/u', $output);
        $this->assertMatchesRegularExpression('/CommandTestFour\s*│\s*failed/u', $output);
    }

    /**
     * Test scheduler:execute without option.
     */
    public function testExecuteWithoutError(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $two = self::findCommand(2, $this->em);
        $four = self::findCommand(4, $this->em);
        $two->setLocked(false);
        $four->setLastReturnCode(0);
        /* @noinspection PhpUnhandledExceptionInspection */
        $this->em->flush();

        // None command should be in error status here.

        // One command is locked in fixture (2), another have a -1 return code as lastReturn (4)
        $output = $this->executeCommand(MonitorCommand::class, ['--dump' => true])->getDisplay();

        $this->assertStringStartsWith('No errors found.', $output);
    }

    /**
     * Build the monitor command with explicit options (the test config has send_ok disabled).
     *
     * @param list<object> $events   dispatched events are collected here
     * @param list<string> $receiver
     */
    private function createMonitorCommand(bool $sendOk, array &$events, array $receiver = ['monitor@example.com']): CommandTester
    {
        $dispatcher = new EventDispatcher();
        foreach ([SchedulerCommandFailedEvent::class, SchedulerCommandMonitorOkEvent::class] as $eventClass) {
            $dispatcher->addListener($eventClass, static function (object $event) use (&$events): void {
                $events[] = $event;
            });
        }

        $command = new MonitorCommand(
            new SchedulerMonitor(self::service(ScheduledCommandStore::class), $dispatcher, 300),
            self::service(DateTimeFormatter::class, 'time.datetime_formatter'),
            $receiver,
            'cronjob monitoring %s, %s',
            $sendOk,
        );
        $command->setApplication(new Application('Test'));

        return new CommandTester($command);
    }

    private function fixAllCommands(): void
    {
        self::findCommand(2, $this->em)->setLocked(false);
        self::findCommand(4, $this->em)->setLastReturnCode(0);
        $this->em->flush();
    }

    public function testSendOkDispatchesOkEventWhenNoErrors(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->fixAllCommands();

        $events = [];
        $tester = $this->createMonitorCommand(true, $events);

        $this->assertSame(0, $tester->execute([]));
        $this->assertCount(1, $events);
        $this->assertInstanceOf(SchedulerCommandMonitorOkEvent::class, $events[0]);
    }

    public function testNoOkEventWithoutSendOk(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->fixAllCommands();

        $events = [];
        $tester = $this->createMonitorCommand(false, $events);

        $this->assertSame(0, $tester->execute([]));
        $this->assertSame([], $events);
    }

    public function testFailedCommandsDispatchFailedEventOnly(): void
    {
        $this->loadScheduledCommandFixtures();

        $events = [];
        $tester = $this->createMonitorCommand(true, $events);

        $this->assertSame(0, $tester->execute([]));
        $this->assertCount(1, $events);
        $this->assertInstanceOf(SchedulerCommandFailedEvent::class, $events[0]);
        $this->assertCount(2, $events[0]->getFailedCommands());
    }

    public function testDumpShowsMailSubject(): void
    {
        $this->loadScheduledCommandFixtures();

        $events = [];
        $tester = $this->createMonitorCommand(false, $events);
        $tester->execute(['--dump' => true]);

        $this->assertStringContainsString('Mail subject: cronjob monitoring '.gethostname().', ', $tester->getDisplay());
        $this->assertSame([], $events, '--dump never sends');
    }

    public function testDumpWithoutErrorsShowsSubjectOnlyWithSendOk(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->fixAllCommands();

        $events = [];
        $tester = $this->createMonitorCommand(false, $events);
        $tester->execute(['--dump' => true]);
        $this->assertStringNotContainsString('Mail subject:', $tester->getDisplay());

        $tester = $this->createMonitorCommand(true, $events);
        $tester->execute(['--dump' => true]);
        $this->assertStringStartsWith('No errors found.', $tester->getDisplay());
        $this->assertStringContainsString('Mail subject:', $tester->getDisplay());
        $this->assertSame([], $events, '--dump never sends');
    }

    public function testReceiverIsRequiredWithoutDump(): void
    {
        $this->loadScheduledCommandFixtures();

        $events = [];
        $tester = $this->createMonitorCommand(true, $events, []);

        $this->assertSame(1, $tester->execute([]));
        $this->assertStringContainsString('Please add receiver in configuration.', $tester->getDisplay());
        $this->assertSame([], $events);
    }

    /**
     * A command that never ran, and never can: its cron expression matches no date.
     */
    public function testDumpShowsInvalidSchedule(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->fixAllCommands();
        $this->em->getConnection()->executeStatement("UPDATE scheduled_command SET cron_expression = '0 0 30 2 *', last_execution = NULL WHERE id = 1");
        $this->em->clear();

        $output = $this->executeCommand(MonitorCommand::class, ['--dump' => true])->getDisplay();

        $this->assertStringContainsString('CommandTestOne', $output);
        $this->assertStringContainsString('invalid schedule', $output);
        $this->assertStringNotContainsString(' ago', $output);
    }
}
