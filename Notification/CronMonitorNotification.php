<?php

namespace Dukecity\CommandSchedulerBundle\Notification;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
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
     */
    public function __construct(private readonly array $scheduledCommands, private readonly string $subject)
    {
        parent::__construct(self::formatSubject($subject));
    }

    /**
     * Fill the "monitor_mail_subject" placeholders: 1st %s = hostname, 2nd %s = date.
     */
    public static function formatSubject(string $subject): string
    {
        return sprintf($subject, gethostname(), date('Y-m-d H:i:s'));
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

        $arrFailedCommandNames = [];
        foreach ($this->scheduledCommands as $cmd) {
            $arrFailedCommandNames[] = $cmd->getName();
        }

        return new ChatMessage('[CronMonitoring] The following commands need to be checked. 
            '.implode(', ', $arrFailedCommandNames));
    }

    public function getContent(): string
    {
        if ($this->isOk()) {
            return "CronMonitoring: No errors found. All scheduled commands are fine.";
        }

        $message = '';
        foreach ($this->scheduledCommands as $command) {
            $message .= sprintf(
                "%s: returncode %s, locked: %s, last execution: %s\n\n",
                $command->getName(),
                $command->getLastReturnCode(),
                $command->getLocked(),
                $command->getLastExecution()?->format('Y-m-d H:i') ?? 'never'
            );
        }

        return "CronMonitoring: The following commands need to be checked.\n\n".$message;
    }

    public function asEmailMessage(
        Recipient | EmailRecipientInterface $recipient,
        ?string $transport = null
    ): ?EmailMessage {
        return EmailMessage::fromNotification($this, $recipient);
    }
}
