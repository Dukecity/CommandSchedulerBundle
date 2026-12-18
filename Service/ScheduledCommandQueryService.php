<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\TransactionRequiredException;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Psr\Clock\ClockInterface;

/**
 * Service for querying scheduled commands.
 *
 * This service provides all query methods needed by the bundle,
 * independent of the repository class used by the entity.
 */
class ScheduledCommandQueryService
{
    /**
     * @param class-string<ScheduledCommandInterface> $scheduledCommandClass
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly string $scheduledCommandClass,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Find all enabled commands ordered by priority.
     *
     * @return ScheduledCommandInterface[]
     */
    public function findEnabledCommand(): array
    {
        return $this->em->getRepository($this->scheduledCommandClass)
            ->findBy(['disabled' => false, 'locked' => false], ['priority' => 'DESC']);
    }

    /**
     * Find all locked commands.
     *
     * @return ScheduledCommandInterface[]
     */
    public function findLockedCommand(): array
    {
        return $this->em->getRepository($this->scheduledCommandClass)
            ->findBy(['disabled' => false, 'locked' => true], ['priority' => 'DESC']);
    }

    /**
     * Find all failed commands.
     *
     * @return ScheduledCommandInterface[]
     */
    public function findFailedCommand(): array
    {
        $result = $this->em->createQueryBuilder()
            ->select('command')
            ->from($this->scheduledCommandClass, 'command')
            ->where('command.disabled = :disabled')
            ->andWhere('command.lastReturnCode != :lastReturnCode')
            ->setParameter('lastReturnCode', 0)
            ->setParameter('disabled', false)
            ->getQuery()
            ->getResult();

        if (!is_array($result)) {
            return [];
        }

        return array_values(array_filter(
            $result,
            static fn (mixed $command): bool => $command instanceof ScheduledCommandInterface
        ));
    }

    /**
     * Find all enabled commands that need to be executed ordered by priority.
     * Commands with an invalid cron expression are skipped.
     *
     * @return ScheduledCommandInterface[]
     */
    public function findCommandsToExecute(): array
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable();

        return array_values(array_filter(
            $this->findEnabledCommand(),
            static function (ScheduledCommandInterface $command) use ($now): bool {
                try {
                    return CronSchedule::isDue($command, $now);
                } catch (\InvalidArgumentException) {
                    return false;
                }
            }
        ));
    }

    /**
     * Find all failed and timed out commands.
     *
     * @param int|false $lockTimeout seconds after which a locked command is timed out, false: locked commands never time out
     *
     * @return ScheduledCommandInterface[]
     */
    public function findFailedAndTimeoutCommands(int|false $lockTimeout = false): array
    {
        $failedCommands = $this->findFailedCommand();

        if (false !== $lockTimeout) {
            $lockedCommands = $this->findLockedCommand();
            foreach ($lockedCommands as $lockedCommand) {
                $now = time();
                $lastExecution = $lockedCommand->getLastExecution();
                if (null === $lastExecution || $lastExecution->getTimestamp() + $lockTimeout < $now) {
                    $failedCommands[] = $lockedCommand;
                }
            }
        }

        return $failedCommands;
    }

    /**
     * Get a command only if it's not locked, using pessimistic locking.
     *
     * @throws NonUniqueResultException
     * @throws TransactionRequiredException
     */
    public function getNotLockedCommand(ScheduledCommandInterface $command): ?ScheduledCommandInterface
    {
        $query = $this->em->createQueryBuilder()
            ->select('command')
            ->from($this->scheduledCommandClass, 'command')
            ->where('command.locked = false')
            ->andWhere('command.id = :id')
            ->setParameter('id', $command->getId())
            ->getQuery();

        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);

        $result = $query->getOneOrNullResult();

        return $result instanceof ScheduledCommandInterface ? $result : null;
    }
}
