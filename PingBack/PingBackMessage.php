<?php

namespace Dukecity\CommandSchedulerBundle\PingBack;

/**
 * A ping back to send later (option "ping_back_async"), handled by PingBackMessageHandler. Route it to an
 * asynchronous Messenger transport, otherwise it is handled right away.
 *
 * The URL may contain a secret token: it is stored in the transport until the message is handled.
 */
final readonly class PingBackMessage
{
    /**
     * @param string $name the scheduled command, for the log
     */
    public function __construct(
        public string $name,
        public string $url,
    ) {
    }
}
