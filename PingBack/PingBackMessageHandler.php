<?php

namespace Dukecity\CommandSchedulerBundle\PingBack;

/**
 * Sends a PingBackMessage. A failed request throws, so the retry strategy (and failure transport) of the Messenger
 * transport applies.
 */
final readonly class PingBackMessageHandler
{
    public function __construct(
        private PingBackSender $sender,
    ) {
    }

    public function __invoke(PingBackMessage $message): void
    {
        if (!$this->sender->send($message->name, $message->url)) {
            throw new \RuntimeException(sprintf('The ping back of the scheduled command "%s" to %s failed.', $message->name, PingBackSender::redactUrl($message->url)));
        }
    }
}
