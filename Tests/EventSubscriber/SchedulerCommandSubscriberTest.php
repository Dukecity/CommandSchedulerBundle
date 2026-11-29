<?php

namespace Dukecity\CommandSchedulerBundle\Tests\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\EventSubscriber\SchedulerCommandSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class SchedulerCommandSubscriberTest extends TestCase
{
    private function dispatchPostExecution(string $pingBackUrl, bool $allowPrivateNetwork, MockHttpClient $client): void
    {
        $subscriber = new SchedulerCommandSubscriber(
            new NullLogger(),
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
}
