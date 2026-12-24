<?php

namespace Dukecity\CommandSchedulerBundle\Notification;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Dukecity\CommandSchedulerBundle\Service\SecretRedactor;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Notification\ChatNotificationInterface;
use Symfony\Component\Notifier\Notification\EmailNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * A scheduled command failed (option "failure_notification"), sent right after its run.
 */
class CommandFailedNotification extends Notification implements EmailNotificationInterface, ChatNotificationInterface
{
    /**
     * @param string      $subject placeholders: {name}, {command}, {status}, {host}
     * @param string|null $output  the end of the output (option "execution_history.output_length")
     */
    public function __construct(
        private readonly ScheduledCommandInterface $scheduledCommand,
        private readonly ExecutionResult $result,
        string $subject,
        private readonly ?string $output = null,
        private readonly ?float $duration = null,
        private readonly ?string $hostname = null,
    ) {
        parent::__construct(strtr($subject, [
            '{name}' => $scheduledCommand->getName(),
            '{command}' => (string) $scheduledCommand->getCommand(),
            '{status}' => $result->status->value,
            '{host}' => (string) $hostname,
        ]));
        $this->importance(self::IMPORTANCE_HIGH);
    }

    public function getScheduledCommand(): ScheduledCommandInterface
    {
        return $this->scheduledCommand;
    }

    public function getResult(): ExecutionResult
    {
        return $this->result;
    }

    public function getContent(): string
    {
        $command = $this->scheduledCommand;
        $lines = [
            sprintf('The scheduled command "%s" failed.', $command->getName()),
            '',
            'Command:     '.SecretRedactor::redact(trim($command->getCommand().' '.$command->getArguments())),
            'Status:      '.$this->result->status->value,
            'Return code: '.$this->result->getReturnCode(),
        ];

        if (null !== $this->result->exception) {
            $lines[] = 'Error:       '.SecretRedactor::redact($this->result->exception->getMessage());
        }
        if (null !== $this->duration) {
            $lines[] = sprintf('Duration:    %.2f s', $this->duration);
        }
        if (null !== $this->hostname) {
            $lines[] = 'Host:        '.$this->hostname;
        }
        if ($command->getRetries() > 0) {
            $lines[] = sprintf('Retries:     %d (all used)', $command->getRetries());
        }
        if (null !== $this->output) {
            $lines[] = '';
            $lines[] = 'End of the output:';
            $lines[] = $this->output;
        }

        return implode("\n", $lines);
    }

    public function asChatMessage(RecipientInterface $recipient, ?string $transport = null): ?ChatMessage
    {
        $message = sprintf('[CommandScheduler] "%s" failed: %s, return code %d', $this->scheduledCommand->getName(), $this->result->status->value, $this->result->getReturnCode());

        if (null !== $this->result->exception) {
            $message .= ' ('.SecretRedactor::redact($this->result->exception->getMessage()).')';
        }

        return new ChatMessage($message.(null !== $this->hostname ? ' on '.$this->hostname : ''));
    }

    public function asEmailMessage(Recipient|EmailRecipientInterface $recipient, ?string $transport = null): ?EmailMessage
    {
        return EmailMessage::fromNotification($this, $recipient);
    }
}
