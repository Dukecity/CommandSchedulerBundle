<?php

namespace Dukecity\CommandSchedulerBundle\Tests\SymfonyScheduler;

use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Dukecity\CommandSchedulerBundle\SymfonyScheduler\CommandSchedulerScheduleProvider;
use Dukecity\CommandSchedulerBundle\SymfonyScheduler\RunDueCommandsMessage;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Scheduler\Generator\MessageContext;

/**
 * Option "symfony_scheduler" (enabled in the test application).
 */
class SymfonySchedulerTest extends KernelTestCase
{
    use TypedTestHelpers;

    public function testScheduleSendsTheMessageEveryMinute(): void
    {
        $messages = new CommandSchedulerScheduleProvider()->getSchedule()->getRecurringMessages();

        $this->assertCount(1, $messages);
        $this->assertSame(
            '2026-01-01 10:01:00',
            $messages[0]->getTrigger()->getNextRunDate(new \DateTimeImmutable('2026-01-01 10:00:30'))?->format('Y-m-d H:i:s')
        );
        $context = new MessageContext('command_scheduler', $messages[0]->getId(), $messages[0]->getTrigger(), new \DateTimeImmutable());
        $this->assertEquals([new RunDueCommandsMessage()], [...$messages[0]->getProvider()->getMessages($context)]);
    }

    /**
     * The schedule is registered under its name: "messenger:consume scheduler_command_scheduler" runs it.
     */
    public function testScheduleIsRegistered(): void
    {
        self::bootKernel();
        $tester = new CommandTester(new Application(self::bootedKernel())->find('debug:scheduler'));
        $tester->execute(['schedule' => ['command_scheduler']]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('* * * * *', $tester->getDisplay());
        $this->assertStringContainsString(RunDueCommandsMessage::class, $tester->getDisplay());
    }

    /**
     * The handler runs the due commands like scheduler:execute; a failed command does not fail the message.
     */
    public function testHandlerRunsTheDueCommands(): void
    {
        self::databaseTool()->loadFixtures([LoadScheduledCommandData::class]);

        $statuses = $this->dispatch();

        $this->assertSame(ExecutionStatus::Succeeded, $statuses['CommandTestOne'] ?? null);
        // excluded by the test configuration (namespace "scheduler")
        $this->assertSame(ExecutionStatus::NotAllowed, $statuses['CommandTestFive'] ?? null);
        $this->assertNotNull(self::findCommandByName('CommandTestOne')->getLastExecution());

        $this->assertSame([], $this->dispatch(), 'nothing is due any more');
    }

    /**
     * @return array<mixed>
     */
    private function dispatch(): array
    {
        $envelope = self::service(MessageBusInterface::class, 'messenger.default_bus')->dispatch(new RunDueCommandsMessage());
        $stamp = $envelope->last(HandledStamp::class);
        $this->assertNotNull($stamp, 'handled synchronously');

        return self::asArray($stamp->getResult());
    }
}
