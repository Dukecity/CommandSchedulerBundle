<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackMessage;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackSender;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * After an execution, POST to the "ping back URL" of the command (success) or its "ping back failed URL" (failure),
 * e.g. to a heartbeat service like healthchecks.io.
 *
 * Without a message bus the request runs inside the scheduler, before the next scheduled command (limited to
 * PingBackSender::DEFAULT_TIMEOUT seconds). With "ping_back_async" it is dispatched as PingBackMessage: a Messenger
 * worker sends it, the scheduler goes on right away.
 */
class PingBackSubscriber implements EventSubscriberInterface
{
    public const float DEFAULT_TIMEOUT = PingBackSender::DEFAULT_TIMEOUT;

    private LoggerInterface $logger;

    /**
     * @param bool                     $pingBack       option "ping_back": ping on success
     * @param bool                     $pingBackFailed option "ping_back_failed": ping on failure
     * @param MessageBusInterface|null $messageBus     option "ping_back_async": dispatch PingBackMessage instead
     */
    public function __construct(
        private readonly PingBackSender $sender,
        private readonly bool $pingBack = true,
        private readonly bool $pingBackFailed = true,
        private readonly ?MessageBusInterface $messageBus = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SchedulerCommandPostExecutionEvent::class => ['onScheduledCommandPostExecution', 30],
        ];
    }

    public function onScheduledCommandPostExecution(SchedulerCommandPostExecutionEvent $event): void
    {
        $command = $event->getCommand();

        [$pingBackUrl, $enabled] = 0 === $event->getResult()
            ? [$command->getPingBackUrl(), $this->pingBack]
            : [$command->getPingBackFailedUrl(), $this->pingBackFailed];

        if (!$enabled || null === $pingBackUrl || '' === $pingBackUrl) {
            return;
        }

        if (null === $this->messageBus) {
            $this->sender->send($command->getName(), $pingBackUrl);

            return;
        }

        try {
            $this->messageBus->dispatch(new PingBackMessage($command->getName(), $pingBackUrl));
        } catch (\Throwable $e) {
            // the message is not routed to an asynchronous transport and was handled (and failed) right away, or the
            // transport is down: never stop the scheduler (a failed request was logged by the sender)
            $this->logger->error('ScheduledCommand: PingBack could not be dispatched', [
                'name' => $command->getName(),
                'pingBackUrl' => PingBackSender::redactUrl($pingBackUrl),
                'message' => str_replace($pingBackUrl, PingBackSender::redactUrl($pingBackUrl), $e->getMessage()),
            ]);
        }
    }

    /**
     * @see PingBackSender::redactUrl()
     */
    public static function redactUrl(string $url): string
    {
        return PingBackSender::redactUrl($url);
    }
}
