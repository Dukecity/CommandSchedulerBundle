<?php

namespace Dukecity\CommandSchedulerBundle\Command;

use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;

/**
 * The stop conditions of scheduler:start (--time-limit, --memory-limit, --max-runs).
 *
 * @internal
 */
final readonly class SchedulerLimits
{
    public function __construct(
        public ?int $timeLimit = null,
        public ?int $memoryLimit = null,
        public ?int $maxRuns = null,
    ) {
    }

    public static function fromInput(InputInterface $input): self
    {
        $memoryLimit = $input->getOption('memory-limit');
        if (null !== $memoryLimit && !is_string($memoryLimit)) {
            throw new InvalidOptionException('Invalid --memory-limit, use e.g. 128M.');
        }

        return new self(
            self::positiveInt($input->getOption('time-limit'), 'time-limit'),
            null === $memoryLimit ? null : self::parseBytes($memoryLimit),
            self::positiveInt($input->getOption('max-runs'), 'max-runs'),
        );
    }

    /**
     * @return string|null the reason to stop, null to continue
     */
    public function reached(int $runs, int $elapsedSeconds, int $memoryUsage): ?string
    {
        return match (true) {
            null !== $this->maxRuns && $runs >= $this->maxRuns => sprintf('%d run(s) done (--max-runs)', $runs),
            null !== $this->timeLimit && $elapsedSeconds >= $this->timeLimit => sprintf('time limit of %d seconds reached (--time-limit)', $this->timeLimit),
            null !== $this->memoryLimit && $memoryUsage >= $this->memoryLimit => sprintf('memory limit of %d bytes reached (--memory-limit)', $this->memoryLimit),
            default => null,
        };
    }

    /**
     * "128M", "1G", "512K" or a number of bytes.
     */
    public static function parseBytes(string $value): int
    {
        if (1 !== preg_match('/^\s*(\d+)\s*([kmg]?)b?\s*$/i', $value, $matches)) {
            throw new InvalidOptionException(sprintf('Invalid --memory-limit "%s", use e.g. 128M.', $value));
        }

        $bytes = (int) $matches[1] * match (strtolower($matches[2])) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };

        if ($bytes <= 0) {
            throw new InvalidOptionException('--memory-limit must be positive.');
        }

        return $bytes;
    }

    private static function positiveInt(mixed $value, string $option): ?int
    {
        if (null === $value) {
            return null;
        }

        if (!is_string($value) && !is_int($value) || false === filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            throw new InvalidOptionException(sprintf('--%s must be a positive number.', $option));
        }

        return (int) $value;
    }
}
