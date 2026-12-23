<?php

namespace Dukecity\CommandSchedulerBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Validator\Constraints as AssertDukecity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Base class for scheduled command entities.
 * Extend this class to create custom scheduled command entities with additional properties.
 *
 * @author  Julien Guyon <julienguyon@hotmail.com>
 */
#[ORM\MappedSuperclass]
abstract class BaseScheduledCommand implements ScheduledCommandInterface
{
    public const int TAG_MAX_LENGTH = 50;

    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue(strategy: 'AUTO')]
    protected ?int $id = null;

    // see https://www.doctrine-project.org/projects/doctrine-orm/en/2.9/reference/transactions-and-concurrency.html
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    protected int $version = 0;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    protected ?\DateTimeImmutable $createdAt = null;

    #[Assert\NotBlank]
    #[ORM\Column(type: Types::STRING, length: 150, unique: true, nullable: false)]
    protected string $name = '';

    #[Assert\NotBlank]
    #[AssertDukecity\AllowedCommand]
    #[ORM\Column(type: Types::STRING, length: 200, nullable: false)]
    protected string $command = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    protected ?string $arguments = null;

    /**
     * @see http://www.abunchofutils.com/utils/developer/cron-expression-helper/
     */
    #[Assert\NotBlank]
    #[AssertDukecity\CronExpression]
    #[ORM\Column(type: Types::STRING, length: 200, nullable: true)]
    protected string $cronExpression = '';

    #[Assert\Type(\DateTimeImmutable::class)]
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    protected ?\DateTimeImmutable $lastExecution = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    protected ?int $lastReturnCode = null;

    /** Log's file name (without path). */
    // #[Assert\NoSuspiciousCharacters] available in Symfony 6.3 only
    #[Assert\NotEqualTo('.log')]
    // plain file name only: no directory separators, must end with ".log"
    #[Assert\Regex('/^[\w\-.À-ÿ]+\.log$/uD')]
    #[ORM\Column(type: Types::STRING, length: 150, nullable: true)]
    protected ?string $logFile = null;

    // #[Assert\Type(Integer::class)]
    #[ORM\Column(type: Types::INTEGER, nullable: false)]
    protected int $priority = 0;

    /** If true, command will be execute next time regardless cron expression. */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    protected bool $executeImmediately = false;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    protected bool $disabled = false;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    protected bool $locked = false;

    #[Assert\Url(requireTld: true)]
    #[ORM\Column(type: Types::STRING, nullable: true)]
    protected ?string $pingBackUrl = null;

    #[Assert\Url(requireTld: true)]
    #[ORM\Column(type: Types::STRING, nullable: true)]
    protected ?string $pingBackFailedUrl = null;

    #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
    protected string $notes = '';

    /**
     * Seconds after which the command counts as timed out: with "process_isolation" its process is stopped (the run
     * fails with return code -1), the monitor reports it if it is still locked (instead of "lock_timeout").
     * null: the options "process_timeout" and "lock_timeout" apply.
     */
    #[Assert\Positive]
    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    protected ?int $timeout = null;

    /**
     * Runs missed while the scheduler was not running or the command was still running: true (default) runs the
     * command once as soon as possible, false skips them (the command runs at its next cron match). See CronSchedule.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    protected bool $catchUp = true;

    /**
     * Retries of a failed run (return code not 0, exception, timeout; not for a command that is not allowed or not
     * found): the command runs again "retryDelay" seconds later, up to this many times. 0: no retries.
     */
    #[Assert\Range(min: 0, max: 100)]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    protected int $retries = 0;

    /**
     * Seconds between a failed run and its retry.
     */
    #[Assert\Positive]
    #[ORM\Column(name: 'retry_delay', type: Types::INTEGER, options: ['default' => 60])]
    protected int $retryDelay = 60;

    /**
     * State: retries made since the last run that succeeded (or used up all retries).
     */
    #[ORM\Column(name: 'retry_count', type: Types::INTEGER, options: ['default' => 0])]
    protected int $retryCount = 0;

    /**
     * State: when the pending retry is due, null: none (see CronSchedule).
     */
    #[ORM\Column(name: 'retry_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    protected ?\DateTimeImmutable $retryAt = null;

    /**
     * Created by scheduler:sync from #[AsScheduledCommand] or the option "scheduled_commands": the next sync
     * overwrites its definition (command, arguments, schedule, ...) and disables or removes it once its definition is
     * gone. Commands created in the GUI or with scheduler:add are never touched by the sync.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    protected bool $definedInCode = false;

    /**
     * Free-form labels to group and filter commands (e.g. "billing", "nightly").
     * Nullable so the column can be added to existing tables without a default value.
     *
     * @var list<string>|null
     */
    #[Assert\All([
        new Assert\NotBlank(),
        new Assert\Length(max: self::TAG_MAX_LENGTH),
    ])]
    #[ORM\Column(type: Types::JSON, nullable: true)]
    protected ?array $tags = [];

    /**
     * Init new ScheduledCommand.
     */
    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->version = 1;
    }

    public function __toString(): string
    {
        return $this->name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getCommand(): string
    {
        return $this->command;
    }

    public function setCommand(string $command): static
    {
        $this->command = $command;

        return $this;
    }

    public function getArguments(): ?string
    {
        return $this->arguments;
    }

    public function setArguments(?string $arguments): static
    {
        $this->arguments = $arguments;

        return $this;
    }

    public function getCronExpression(): string
    {
        return $this->cronExpression;
    }

    public function setCronExpression(string $cronExpression): static
    {
        $this->cronExpression = $cronExpression;

        return $this;
    }

    public function getLastExecution(): ?\DateTimeImmutable
    {
        return $this->lastExecution;
    }

    public function setLastExecution(\DateTimeImmutable $lastExecution): static
    {
        $this->lastExecution = $lastExecution;

        return $this;
    }

    public function getLogFile(): ?string
    {
        return $this->logFile;
    }

    public function setLogFile(?string $logFile): static
    {
        $this->logFile = $logFile;

        return $this;
    }

    public function getLastReturnCode(): ?int
    {
        return $this->lastReturnCode;
    }

    public function setLastReturnCode(?int $lastReturnCode): static
    {
        $this->lastReturnCode = $lastReturnCode;

        return $this;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): static
    {
        $this->priority = $priority;

        return $this;
    }

    public function isExecuteImmediately(): bool
    {
        return $this->executeImmediately;
    }

    public function setExecuteImmediately(bool $executeImmediately): static
    {
        $this->executeImmediately = $executeImmediately;

        return $this;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function setDisabled(bool $disabled): static
    {
        $this->disabled = $disabled;

        return $this;
    }

    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function setLocked(bool $locked): static
    {
        $this->locked = $locked;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getPingBackUrl(): ?string
    {
        return $this->pingBackUrl;
    }

    public function setPingBackUrl(?string $pingBackUrl): static
    {
        $this->pingBackUrl = $pingBackUrl;

        return $this;
    }

    public function getPingBackFailedUrl(): ?string
    {
        return $this->pingBackFailedUrl;
    }

    public function setPingBackFailedUrl(?string $pingBackFailedUrl): static
    {
        $this->pingBackFailedUrl = $pingBackFailedUrl;

        return $this;
    }

    public function getTimeout(): ?int
    {
        return $this->timeout;
    }

    public function setTimeout(?int $timeout): static
    {
        $this->timeout = $timeout;

        return $this;
    }

    public function isCatchUp(): bool
    {
        return $this->catchUp;
    }

    public function setCatchUp(bool $catchUp): static
    {
        $this->catchUp = $catchUp;

        return $this;
    }

    public function getRetries(): int
    {
        return $this->retries;
    }

    public function setRetries(int $retries): static
    {
        $this->retries = $retries;

        return $this;
    }

    public function getRetryDelay(): int
    {
        return $this->retryDelay;
    }

    public function setRetryDelay(int $retryDelay): static
    {
        $this->retryDelay = $retryDelay;

        return $this;
    }

    public function getRetryCount(): int
    {
        return $this->retryCount;
    }

    public function setRetryCount(int $retryCount): static
    {
        $this->retryCount = $retryCount;

        return $this;
    }

    public function getRetryAt(): ?\DateTimeImmutable
    {
        return $this->retryAt;
    }

    public function setRetryAt(?\DateTimeImmutable $retryAt): static
    {
        $this->retryAt = $retryAt;

        return $this;
    }

    public function isDefinedInCode(): bool
    {
        return $this->definedInCode;
    }

    public function setDefinedInCode(bool $definedInCode): static
    {
        $this->definedInCode = $definedInCode;

        return $this;
    }

    public function getNotes(): string
    {
        return $this->notes;
    }

    public function setNotes(string $notes): static
    {
        $this->notes = $notes;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->tags ?? [];
    }

    /**
     * Tags are trimmed, empty tags and duplicates are removed (case-sensitive).
     *
     * @param iterable<string> $tags
     */
    public function setTags(iterable $tags): static
    {
        $normalized = [];
        foreach ($tags as $tag) {
            $tag = trim((string) $tag);
            if ('' !== $tag && !in_array($tag, $normalized, true)) {
                $normalized[] = $tag;
            }
        }

        $this->tags = $normalized;

        return $this;
    }

    public function hasTag(string $tag): bool
    {
        return in_array($tag, $this->getTags(), true);
    }

    /**
     * The next execution, as scheduler:execute will do it (see CronSchedule): overdue commands return now.
     *
     * @return \DateTime|null null if the command is disabled, locked (running) or its cron expression is invalid
     *                        (see CronSchedule::isValid())
     */
    public function getNextRunDate(bool $checkExecuteImmediately = true): ?\DateTime
    {
        try {
            $nextRunDate = CronSchedule::getNextRunDate($this, new \DateTimeImmutable(), $checkExecuteImmediately);
        } catch (\InvalidArgumentException) {
            // a display helper: one invalid row (SQL, old data, cron library upgrade) must not break a whole list
            return null;
        }

        return null === $nextRunDate ? null : \DateTime::createFromImmutable($nextRunDate);
    }
}
