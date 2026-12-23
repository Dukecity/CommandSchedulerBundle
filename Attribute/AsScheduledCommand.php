<?php

namespace Dukecity\CommandSchedulerBundle\Attribute;

/**
 * Schedules the console command it is put on: scheduler:sync creates (and keeps up to date) a scheduled command with
 * these values. Repeatable, e.g. for the same command with other arguments (give each one a name).
 *
 *     #[AsCommand(name: 'app:report')]
 *     #[AsScheduledCommand(cron: '0 6 * * *', arguments: '--daily', name: 'daily-report')]
 *     #[AsScheduledCommand(cron: '0 7 * * 1', arguments: '--weekly', name: 'weekly-report')]
 *     class ReportCommand extends Command
 *
 * The command service must be autoconfigured (the default of Symfony applications).
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class AsScheduledCommand
{
    /**
     * @param string|null  $name    name of the scheduled command, default: the name of the console command
     * @param list<string> $tags
     * @param bool         $enabled the state of a new scheduled command; the sync never enables or disables an
     *                              existing one (an operator may have disabled it)
     */
    public function __construct(
        public string $cron,
        public ?string $name = null,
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
     * The attributes of the service tag "dukecity_command_scheduler.scheduled_command".
     *
     * @return array<string, string|int|bool|list<string>|null>
     */
    public function toTagAttributes(): array
    {
        return [
            'name' => $this->name,
            'cron' => $this->cron,
            'arguments' => $this->arguments,
            'priority' => $this->priority,
            'log_file' => $this->logFile,
            'tags' => $this->tags,
            'timeout' => $this->timeout,
            'catch_up' => $this->catchUp,
            'enabled' => $this->enabled,
            'retries' => $this->retries,
            'retry_delay' => $this->retryDelay,
        ];
    }
}
