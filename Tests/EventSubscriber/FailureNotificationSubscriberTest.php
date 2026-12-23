<?php

namespace Dukecity\CommandSchedulerBundle\Tests\EventSubscriber;

use App\Tests\App\RecordingNotifier;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\EventSubscriber\FailureNotificationSubscriber;
use Dukecity\CommandSchedulerBundle\Notification\CommandFailedNotification;
use Dukecity\CommandSchedulerBundle\Service\ExecutionProfile;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

class FailureNotificationSubscriberTest extends TestCase
{
    private RecordingNotifier $notifier;

    /** @var AbstractLogger&object{messages: list<string>} */
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->notifier = new RecordingNotifier();
        $this->logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                \assert(\is_string($level));
                $this->messages[] = $level.': '.$message;
            }
        };
    }

    private static function command(): ScheduledCommand
    {
        return new ScheduledCommand()->setName('report')->setCommand('app:report')->setArguments('--daily');
    }

    private static function event(ScheduledCommand $command, ?ExecutionResult $result, ?string $output = null): SchedulerCommandPostExecutionEvent
    {
        $profile = new ExecutionProfile(new \DateTimeImmutable('2026-06-15 12:00:00'), new \DateTimeImmutable('2026-06-15 12:00:03'));

        return new SchedulerCommandPostExecutionEvent($command, $result?->getReturnCode() ?? 0, null, $profile, $result?->exception, $result, $output);
    }

    public function testFailureIsNotified(): void
    {
        $subscriber = new FailureNotificationSubscriber($this->logger, $this->notifier, ['ops@example.com'], ['email', 'chat/slack'], '{name} {command} {status} {host}', 'web1');

        $subscriber->onPostExecution(self::event(self::command(), ExecutionResult::fromExitCode(3), 'last line'));

        $this->assertCount(1, $this->notifier->notifications());
        [$notification, $recipients] = $this->notifier->notifications()[0];
        $this->assertInstanceOf(CommandFailedNotification::class, $notification);
        $this->assertSame('report app:report failed web1', $notification->getSubject());
        $this->assertSame(['email', 'chat/slack'], $notification->getChannels($recipients[0]));
        $this->assertSame(Notification::IMPORTANCE_HIGH, $notification->getImportance());
        $this->assertStringContainsString('last line', $notification->getContent());
        $this->assertStringContainsString('Duration:    3.00 s', $notification->getContent());
        $this->assertInstanceOf(EmailRecipientInterface::class, $recipients[0]);
        $this->assertSame('ops@example.com', $recipients[0]->getEmail());
    }

    /**
     * Without channels: the channel policy of the notifier decides; without recipients: chat / push only.
     */
    public function testNoChannelsAndNoRecipients(): void
    {
        $subscriber = new FailureNotificationSubscriber($this->logger, $this->notifier, [], []);

        $subscriber->onPostExecution(self::event(self::command(), ExecutionResult::fromExitCode(1)));

        [$notification, $recipients] = $this->notifier->notifications()[0];
        $this->assertSame([], $recipients);
        $this->assertSame([], $notification->getChannels($this->createStub(RecipientInterface::class)));
        $this->assertStringContainsString('Scheduled command "report" failed', $notification->getSubject());
    }

    /**
     * @return iterable<string, array{ExecutionResult|null}>
     */
    public static function provideNotNotified(): iterable
    {
        yield 'succeeded' => [ExecutionResult::fromExitCode(0)];
        yield 'locked' => [ExecutionResult::locked()];
        yield 'skipped' => [ExecutionResult::skipped()];
        yield 'no result' => [null];
    }

    #[DataProvider('provideNotNotified')]
    public function testOnlyFailuresAreNotified(?ExecutionResult $result): void
    {
        new FailureNotificationSubscriber($this->logger, $this->notifier)->onPostExecution(self::event(self::command(), $result));

        $this->assertSame([], $this->notifier->notifications());
    }

    /**
     * A failed run that is retried is not reported, the last retry is.
     */
    public function testOnlyTheLastRetryIsNotified(): void
    {
        $subscriber = new FailureNotificationSubscriber($this->logger, $this->notifier, ['ops@example.com']);
        $command = self::command()->setRetries(2)->setRetryCount(1);

        $subscriber->onPostExecution(self::event($command, ExecutionResult::fromExitCode(1)));
        $this->assertSame([], $this->notifier->notifications());

        $subscriber->onPostExecution(self::event($command->setRetryCount(2), ExecutionResult::fromExitCode(1)));
        $this->assertCount(1, $this->notifier->notifications());
        $this->assertStringContainsString('Retries:     2 (all used)', $this->notifier->notifications()[0][0]->getContent());

        // not retryable: reported at once
        $subscriber->onPostExecution(self::event($command->setRetryCount(0), ExecutionResult::fromThrowable(new \Symfony\Component\Console\Exception\CommandNotFoundException('no such command'))));
        $this->assertCount(2, $this->notifier->notifications());
    }

    public function testWithoutNotifierAWarningIsLogged(): void
    {
        new FailureNotificationSubscriber($this->logger, null)->onPostExecution(self::event(self::command(), ExecutionResult::fromExitCode(1)));

        $this->assertSame(['warning: Failure notification not sent: the notifier is not configured (framework.notifier)'], $this->logger->messages);
    }

    public function testFailingNotifierIsLogged(): void
    {
        $notifier = $this->createStub(NotifierInterface::class);
        $notifier->method('send')->willThrowException(new \RuntimeException('no transport'));

        new FailureNotificationSubscriber($this->logger, $notifier)->onPostExecution(self::event(self::command(), ExecutionResult::fromExitCode(1)));

        $this->assertSame(['error: Failure notification could not be sent'], $this->logger->messages);
    }

    public function testSubscribedEvent(): void
    {
        $this->assertArrayHasKey(SchedulerCommandPostExecutionEvent::class, FailureNotificationSubscriber::getSubscribedEvents());
    }
}
