<?php

namespace Dukecity\CommandSchedulerBundle\Tests\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\EventSubscriber\SchedulerCommandSubscriber;
use Dukecity\CommandSchedulerBundle\Notification\CronMonitorNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

class SchedulerCommandSubscriberTest extends TestCase
{
    private function dispatchPostExecution(string $pingBackUrl, bool $allowPrivateNetwork, MockHttpClient $client, ?LoggerInterface $logger = null): void
    {
        $subscriber = new SchedulerCommandSubscriber(
            $logger ?? new NullLogger(),
            $this->createStub(EntityManagerInterface::class),
            $client,
            null,
            ping_back_allow_private_network: $allowPrivateNetwork,
        );

        $command = (new ScheduledCommand())
            ->setName('ping')
            ->setPingBackUrl($pingBackUrl);

        $now = new \DateTimeImmutable();
        $subscriber->onScheduledCommandPostExecution(new SchedulerCommandPostExecutionEvent(
            $command,
            0,
            null,
            ['startRun' => $now, 'endRun' => $now, 'runtime' => $now->diff($now)]
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function privateUrlProvider(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/ping'];
        yield 'private 10/8' => ['http://10.0.0.1/ping'];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'ipv6 loopback' => ['http://[::1]/ping'];
    }

    #[DataProvider('privateUrlProvider')]
    public function testPingBackToPrivateNetworkIsBlocked(string $url): void
    {
        $client = new MockHttpClient(new MockResponse('ok'));

        $this->dispatchPostExecution($url, false, $client);

        $this->assertSame(0, $client->getRequestsCount(), $url);
    }

    #[DataProvider('privateUrlProvider')]
    public function testPingBackToPrivateNetworkCanBeAllowed(string $url): void
    {
        $client = new MockHttpClient(new MockResponse('ok'));

        $this->dispatchPostExecution($url, true, $client);

        $this->assertSame(1, $client->getRequestsCount(), $url);
    }

    public function testPingBackToPublicAddressIsSent(): void
    {
        $client = new MockHttpClient(new MockResponse('ok'));

        $this->dispatchPostExecution('http://93.184.215.14/ping', false, $client);

        $this->assertSame(1, $client->getRequestsCount());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function redactUrlProvider(): iterable
    {
        yield 'token in path' => ['https://hc-ping.com/1234-abcd', 'https://hc-ping.com/***'];
        yield 'token in query' => ['https://example.com/ping?token=s3cret', 'https://example.com/***'];
        yield 'credentials and port' => ['https://user:pass@example.com:8443/', 'https://example.com:8443/***'];
        yield 'host only' => ['https://example.com/', 'https://example.com'];
        yield 'ipv6' => ['http://[2001:db8::1]/ping', 'http://[2001:db8::1]/***'];
        yield 'invalid' => ['not a url', '[invalid url]'];
    }

    #[DataProvider('redactUrlProvider')]
    public function testRedactUrl(string $url, string $expected): void
    {
        $this->assertSame($expected, SchedulerCommandSubscriber::redactUrl($url));
    }

    /**
     * Ping back URLs usually contain a secret token: it must not end up in the logs.
     */
    public function testPingBackUrlIsRedactedInLogs(): void
    {
        $url = 'http://93.184.215.14/ping/s3cret-token';

        // non-200 status
        $logger = $this->createRecordingLogger();
        $this->dispatchPostExecution($url, false, new MockHttpClient(new MockResponse('nope', ['http_code' => 500])), $logger);

        // transport error quoting the URL
        $failingClient = new MockHttpClient(static fn (string $method, string $requestUrl) => throw new TransportException(sprintf('Could not reach "%s".', $requestUrl)));
        $this->dispatchPostExecution($url, false, $failingClient, $logger);

        $logged = json_encode($logger->records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('PingBack failed', $logged);
        $this->assertStringContainsString('http://93.184.215.14/***', $logged);
        $this->assertStringNotContainsString('s3cret-token', $logged);
    }

    /**
     * @return AbstractLogger&object{records: list<array{mixed, string, array<mixed>}>}
     */
    private function createRecordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
    }

    public function testMonitorOkEventSendsOkNotification(): void
    {
        $sent = [];
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('send')
            ->willReturnCallback(static function (Notification $notification, RecipientInterface ...$recipients) use (&$sent): void {
                $sent[] = [$notification, $recipients];
            });

        $subscriber = new SchedulerCommandSubscriber(
            new NullLogger(),
            $this->createStub(EntityManagerInterface::class),
            new MockHttpClient(),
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
        $this->assertSame('monitor@example.com', $recipients[0]->getEmail());
    }

    public function testMonitorOkEventIsSubscribed(): void
    {
        $this->assertArrayHasKey(SchedulerCommandMonitorOkEvent::class, SchedulerCommandSubscriber::getSubscribedEvents());
    }

    public function testFailedEventSendsNotification(): void
    {
        $failed = (new ScheduledCommand())->setName('broken')->setLastReturnCode(1);

        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('send')
            ->with($this->callback(static fn (CronMonitorNotification $n): bool => !$n->isOk()));

        $subscriber = new SchedulerCommandSubscriber(
            new NullLogger(),
            $this->createStub(EntityManagerInterface::class),
            new MockHttpClient(),
            $notifier,
            ['monitor@example.com'],
        );

        $subscriber->onScheduledCommandFailed(new SchedulerCommandFailedEvent([$failed]));
    }

    public function testNotificationsAreOptional(): void
    {
        $subscriber = new SchedulerCommandSubscriber(
            new NullLogger(),
            $this->createStub(EntityManagerInterface::class),
            new MockHttpClient(),
            null,
            ['monitor@example.com'],
        );

        // no notifier configured: nothing is sent, nothing fails
        $subscriber->onScheduledCommandFailed(new SchedulerCommandFailedEvent([]));
        $subscriber->onScheduledCommandMonitorOk(new SchedulerCommandMonitorOkEvent());

        $this->addToAssertionCount(1);
    }
}
