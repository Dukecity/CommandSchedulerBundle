<?php

namespace Dukecity\CommandSchedulerBundle\Notification;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\MonitorReason;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Notification\ChatNotificationInterface;
use Symfony\Component\Notifier\Notification\EmailNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

class CronMonitorNotification extends Notification implements EmailNotificationInterface, ChatNotificationInterface
{
    /**
     * @param ScheduledCommandInterface[] $scheduledCommands
     * @param array<int, MonitorReason>   $reasons           why each command is reported, by command id
     */
    public function __construct(
        private readonly array $scheduledCommands,
        private readonly string $subject,
        private readonly array $reasons = [],
    ) {
        parent::__construct(self::formatSubject($subject));
    }

    /**
     * Fill the "monitor_mail_subject" placeholders: 1st %s = hostname, 2nd %s = date, %% = %.
     * Not sprintf(): any other "%" (e.g. "Cron 100%") is kept as it is instead of throwing a ValueError.
     */
    public static function formatSubject(string $subject): string
    {
        $values = [(string) gethostname(), date('Y-m-d H:i:s')];

        return (string) preg_replace_callback(
            '/%([%s])/',
            static function (array $match) use (&$values): string {
                if ('%' === $match[1]) {
                    return '%';
                }

                return array_shift($values) ?? $match[0];
            },
            $subject
        );
    }

    /**
     * No failed commands: an "everything is fine" report (option "send_ok").
     */
    public function isOk(): bool
    {
        return [] === $this->scheduledCommands;
    }

    public function getImportance(): string
    {
        return $this->isOk() ? self::IMPORTANCE_LOW : self::IMPORTANCE_MEDIUM;
    }

    public function asChatMessage(RecipientInterface $recipient, ?string $transport = null): ?ChatMessage
    {
        if ($this->isOk()) {
            return new ChatMessage('[CronMonitoring] No errors found.');
        }

        $failedCommands = array_map(
            fn (ScheduledCommandInterface $command): string => sprintf('%s (%s)', $command->getName(), $this->reasonOf($command)->label()),
            $this->scheduledCommands
        );

        return new ChatMessage('[CronMonitoring] The following commands need to be checked: '.implode(', ', $failedCommands));
    }

    public function getContent(): string
    {
        if ($this->isOk()) {
            return 'CronMonitoring: No errors found. All scheduled commands are fine.';
        }

        $message = '';
        foreach ($this->scheduledCommands as $command) {
            $message .= MonitorReason::describe($command, $this->reasonOf($command))."\n\n";
        }

        return "CronMonitoring: The following commands need to be checked.\n\n".$message;
    }

    private function reasonOf(ScheduledCommandInterface $command): MonitorReason
    {
        return $this->reasons[$command->getId() ?? -1] ?? MonitorReason::of($command);
    }

    public function asEmailMessage(
        Recipient|EmailRecipientInterface $recipient,
        ?string $transport = null,
    ): ?EmailMessage {
        return EmailMessage::fromNotification($this, $recipient);
    }
}
