<?php

namespace Dukecity\CommandSchedulerBundle\Tests\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\EventSubscriber\PingBackSubscriber;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackMessage;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackMessageHandler;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackSender;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Option "ping_back_async" (enabled in the test application, PingBackMessage is routed to an in-memory transport).
 */
class PingBackAsyncTest extends KernelTestCase
{
    use TypedTestHelpers;

    public function testPingBackIsQueuedInsteadOfSent(): void
    {
        self::bootKernel();
        self::service(DatabaseToolCollection::class)->get()->loadFixtures([]);

        $command = new ScheduledCommand()->setName('ping')->setCommand('about')->setCronExpression('@daily')
            ->setPingBackUrl('https://hc-ping.com/s3cret');
        self::service(ScheduledCommandStore::class)->save($command);

        self::service(CommandSchedulerExecution::class)->execute($command, 'test');

        $transport = self::service(InMemoryTransport::class, 'messenger.transport.ping_back');
        $sent = $transport->getSent();
        $this->assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        $this->assertInstanceOf(PingBackMessage::class, $message);
        $this->assertSame(['ping', 'https://hc-ping.com/s3cret'], [$message->name, $message->url]);
    }

    public function testHandlerSendsAndThrowsOnFailureForTheRetryStrategy(): void
    {
        $client = new MockHttpClient([new MockResponse('ok'), new MockResponse('down', ['http_code' => 503])]);
        $handler = new PingBackMessageHandler(new PingBackSender(new NullLogger(), $client, true));

        $handler(new PingBackMessage('ping', 'https://hc-ping.com/s3cret'));
        $this->assertSame(1, $client->getRequestsCount());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The ping back of the scheduled command "ping" to https://hc-ping.com/*** failed.');

        $handler(new PingBackMessage('ping', 'https://hc-ping.com/s3cret'));
    }

    /**
     * A failing dispatch (transport down, or handled right away and failed) is logged without the secret URL and never
     * stops the scheduler.
     */
    public function testFailingDispatchIsLogged(): void
    {
        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                \assert($message instanceof PingBackMessage);

                throw new \RuntimeException('Transport down for '.$message->url.' (https://hc-ping.com:443/s3cret/fail)');
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = json_encode([$level, (string) $message, $context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
        };
        $client = new MockHttpClient();

        $subscriber = new PingBackSubscriber(new PingBackSender(new NullLogger(), $client), true, true, $bus, $logger);
        $subscriber->onScheduledCommandPostExecution(new SchedulerCommandPostExecutionEvent(
            new ScheduledCommand()->setName('ping')->setPingBackFailedUrl('https://hc-ping.com/s3cret/fail'),
            1,
        ));

        $this->assertSame(0, $client->getRequestsCount(), 'not sent by the scheduler');
        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('PingBack could not be dispatched', $logger->records[0]);
        $this->assertStringContainsString('Transport down for https://hc-ping.com/*** (https://hc-ping.com:443/***', $logger->records[0]);
        $this->assertStringNotContainsString('s3cret', $logger->records[0]);
    }

    public function testRedactUrlOfTheSubscriber(): void
    {
        $this->assertSame('https://hc-ping.com/***', PingBackSubscriber::redactUrl('https://hc-ping.com/s3cret'));
    }
}
