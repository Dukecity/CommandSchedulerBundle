<?php

namespace App\Tests\App;

use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * Replaces the notifier of the test application: records the notifications instead of sending them.
 */
class RecordingNotifier implements NotifierInterface
{
    /** @var list<array{Notification, list<RecipientInterface>}> */
    public array $sent = [];

    public function send(Notification $notification, RecipientInterface ...$recipients): void
    {
        $this->sent[] = [$notification, array_values($recipients)];
    }

    /**
     * The notifications sent so far.
     *
     * @return list<array{Notification, list<RecipientInterface>}>
     *
     * @phpstan-impure
     */
    public function notifications(): array
    {
        return $this->sent;
    }
}
