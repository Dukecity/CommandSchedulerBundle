<?php

namespace Dukecity\CommandSchedulerBundle\Sync;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;

/**
 * A scheduled command defined in code (#[AsScheduledCommand] or the option "scheduled_commands"), see
 * ScheduledCommandSynchronizer.
 *
 * It owns the definition of the command (command, arguments, schedule, priority, log file, tags, timeout, catch-up,
 * retries).
 * The state (enabled, last execution, lock, "execute immediately") and the operator fields (ping back URLs, notes)
 * stay as they are in the database.
 */
final readonly class ScheduledCommandDefinition
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public string $name,
        public string $command,
        public string $cronExpression,
        public string $arguments = '',
        public int $priority = 0,
        public ?string $logFile = null,
        public array $tags = [],
        public ?int $timeout = null,
        public bool $catchUp = true,
        public bool $enabled = true,
        public int $retries = 0,
        public int $retryDelay = 60,
    ) {
    }

    /**
     * @param array{name: string, command: string, cron: string, arguments?: string, priority?: int, log_file?: string|null, tags?: list<string>, timeout?: int|null, catch_up?: bool, enabled?: bool, retries?: int, retry_delay?: int} $values
     */
    public static function fromArray(array $values): self
    {
        return new self(
            $values['name'],
            $values['command'],
            $values['cron'],
            $values['arguments'] ?? '',
            $values['priority'] ?? 0,
            $values['log_file'] ?? null,
            $values['tags'] ?? [],
            $values['timeout'] ?? null,
            $values['catch_up'] ?? true,
            $values['enabled'] ?? true,
            $values['retries'] ?? 0,
            $values['retry_delay'] ?? 60,
        );
    }

    /**
     * The fields of the stored command that differ from the definition.
     *
     * @return list<string>
     */
    public function changes(ScheduledCommandInterface $command): array
    {
        $stored = [
            'command' => $command->getCommand(),
            'arguments' => (string) $command->getArguments(),
            'cronExpression' => $command->getCronExpression(),
            'priority' => $command->getPriority(),
            'logFile' => $command->getLogFile(),
            'tags' => $command->getTags(),
            'timeout' => $command->getTimeout(),
            'catchUp' => $command->isCatchUp(),
            'retries' => $command->getRetries(),
            'retryDelay' => $command->getRetryDelay(),
            'definedInCode' => $command->isDefinedInCode(),
        ];

        $changes = [];
        foreach ($stored as $field => $value) {
            if ($value !== $this->expected()[$field]) {
                $changes[] = $field;
            }
        }

        return $changes;
    }

    /**
     * Write the definition into the command. A new command also gets its initial state ("enabled").
     */
    public function applyTo(ScheduledCommandInterface $command): void
    {
        if (null === $command->getId()) {
            $command->setName($this->name)->setDisabled(!$this->enabled);
        }

        $command->setCommand($this->command)
            ->setArguments($this->arguments)
            ->setCronExpression($this->cronExpression)
            ->setPriority($this->priority)
            ->setLogFile($this->logFile)
            ->setTags($this->tags)
            ->setTimeout($this->timeout)
            ->setCatchUp($this->catchUp)
            ->setRetries($this->retries)
            ->setRetryDelay($this->retryDelay)
            ->setDefinedInCode(true);
    }

    /**
     * @return array<string, string|int|bool|list<string>|null>
     */
    private function expected(): array
    {
        return [
            'command' => $this->command,
            'arguments' => $this->arguments,
            'cronExpression' => $this->cronExpression,
            'priority' => $this->priority,
            'logFile' => $this->logFile,
            // as the entity stores them: trimmed, without empty entries and duplicates
            'tags' => array_values(array_unique(array_filter(array_map('trim', $this->tags), static fn (string $tag): bool => '' !== $tag))),
            'timeout' => $this->timeout,
            'catchUp' => $this->catchUp,
            'retries' => $this->retries,
            'retryDelay' => $this->retryDelay,
            'definedInCode' => true,
        ];
    }
}
