<?php

namespace Dukecity\CommandSchedulerBundle\Tests\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\EventSubscriber\PingBackSubscriber;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackSender;
use Dukecity\CommandSchedulerBundle\Service\ExecutionProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class PingBackSubscriberTest extends TestCase
{
    private function dispatchPostExecution(string $pingBackUrl, bool $allowPrivateNetwork, MockHttpClient $client, ?LoggerInterface $logger = null, int $result = 0, bool $pingBackFailed = true): void
    {
        $subscriber = new PingBackSubscriber(
            new PingBackSender($logger ?? new NullLogger(), $client, $allowPrivateNetwork),
            pingBackFailed: $pingBackFailed,
        );

        $command = (new ScheduledCommand())
            ->setName('ping')
            ->setPingBackUrl($pingBackUrl)
            ->setPingBackFailedUrl($pingBackUrl.'/fail');

        $now = new \DateTimeImmutable();
        $subscriber->onScheduledCommandPostExecution(new SchedulerCommandPostExecutionEvent(
            $command,
            $result,
            null,
            new ExecutionProfile($now, $now),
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

    public function testFailedExecutionPingsTheFailedUrlWithATimeout(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['timeout'], $options['max_duration']];

            return new MockResponse('ok');
        });

        $this->dispatchPostExecution('http://93.184.215.14/ping', false, $client, result: 1);

        $this->assertSame([['POST', 'http://93.184.215.14/ping/fail', PingBackSubscriber::DEFAULT_TIMEOUT, PingBackSubscriber::DEFAULT_TIMEOUT]], $requests);
    }

    public function testFailedPingBackCanBeDisabled(): void
    {
        $client = new MockHttpClient(new MockResponse('ok'));

        $this->dispatchPostExecution('http://93.184.215.14/ping', false, $client, result: 1, pingBackFailed: false);

        $this->assertSame(0, $client->getRequestsCount());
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
        $this->assertSame($expected, PingBackSubscriber::redactUrl($url));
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
     * @return iterable<string, array{string}>
     */
    public static function normalizedUrlProvider(): iterable
    {
        yield 'query without path' => ['http://93.184.215.14?token=s3cret-token'];
        yield 'encoded characters' => ['http://93.184.215.14/%7Es3cret-token?t=a b'];
        yield 'quote' => ["http://93.184.215.14/%7Ea's3cret-token"];
    }

    /**
     * The HTTP client normalizes the URL: its exceptions quote another URL than the stored one.
     */
    #[DataProvider('normalizedUrlProvider')]
    public function testNormalizedPingBackUrlIsRedactedInLogs(string $url): void
    {
        $quotedUrl = '';
        $client = new MockHttpClient(static function (string $method, string $requestUrl) use (&$quotedUrl): never {
            $quotedUrl = $requestUrl;

            throw new TransportException(sprintf('Could not reach "%s" in time.', $requestUrl));
        });
        $logger = $this->createRecordingLogger();

        $this->dispatchPostExecution($url, false, $client, $logger);

        $this->assertNotSame($url, $quotedUrl);
        $this->assertCount(1, $logger->records);
        $this->assertSame('Could not reach "http://93.184.215.14/***" in time.', $logger->records[0][2]['message']);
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
}
