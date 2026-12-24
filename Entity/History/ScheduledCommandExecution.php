<?php

namespace Dukecity\CommandSchedulerBundle\Entity\History;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ExecutionProfile;
use Dukecity\CommandSchedulerBundle\Service\ExecutionResult;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Dukecity\CommandSchedulerBundle\Service\SecretRedactor;

/**
 * One execution of a scheduled command (option "execution_history").
 *
 * It refers to the scheduled command by id, without a foreign key: it works with every "scheduled_command_class".
 * Name and command are copied, so the entry stays readable after the scheduled command was changed.
 */
#[ORM\Entity]
#[ORM\Table(name: 'scheduled_command_execution')]
#[ORM\Index(name: 'scheduled_command_execution_command_idx', columns: ['scheduled_command_id', 'id'])]
class ScheduledCommandExecution
{
    /** Longer messages (e.g. of an exception) are truncated. */
    public const int MAX_MESSAGE_LENGTH = 2000;

    // assigned by Doctrine (protected like the id of BaseScheduledCommand)
    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue(strategy: 'AUTO')]
    protected ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'scheduled_command_id', type: Types::INTEGER)]
        private int $scheduledCommandId,
        #[ORM\Column(type: Types::STRING, length: 150)]
        private string $name,
        #[ORM\Column(type: Types::STRING, length: 200)]
        private string $command,
        #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $startedAt,
        #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $finishedAt,
        #[ORM\Column(type: Types::STRING, length: 30, enumType: ExecutionStatus::class)]
        private ExecutionStatus $status,
        #[ORM\Column(name: 'return_code', type: Types::INTEGER)]
        private int $returnCode,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $message = null,
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        private ?string $hostname = null,
        // the end of the output (option "execution_history.output_length")
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $output = null,
    ) {
        if (null !== $this->message && mb_strlen($this->message) > self::MAX_MESSAGE_LENGTH) {
            $this->message = mb_substr($this->message, 0, self::MAX_MESSAGE_LENGTH - 1).'…';
        }
    }

    public static function fromResult(
        ScheduledCommandInterface $scheduledCommand,
        ExecutionResult $result,
        ExecutionProfile $profile,
        ?string $hostname = null,
        ?string $output = null,
    ): self {
        $id = $scheduledCommand->getId();
        if (null === $id) {
            throw new \InvalidArgumentException('Only executions of stored scheduled commands can be recorded.');
        }

        return new self(
            $id,
            $scheduledCommand->getName(),
            $scheduledCommand->getCommand(),
            $profile->startRun,
            $profile->endRun,
            $result->status,
            $result->getReturnCode(),
            // shown in the GUI and returned by the API
            null === $result->exception ? null : SecretRedactor::redact($result->exception->getMessage()),
            $hostname,
            $output,
        );
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getScheduledCommandId(): int
    {
        return $this->scheduledCommandId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCommand(): string
    {
        return $this->command;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): \DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * Runtime in seconds (with microseconds, if the database stores them).
     */
    public function getDuration(): float
    {
        return max(0.0, (float) $this->finishedAt->format('U.u') - (float) $this->startedAt->format('U.u'));
    }

    public function getStatus(): ExecutionStatus
    {
        return $this->status;
    }

    public function isSuccessful(): bool
    {
        return ExecutionStatus::Succeeded === $this->status;
    }

    public function getReturnCode(): int
    {
        return $this->returnCode;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    /**
     * The end of the output of the command (option "execution_history.output_length").
     */
    public function getOutput(): ?string
    {
        return $this->output;
    }

    public function getHostname(): ?string
    {
        return $this->hostname;
    }
}
