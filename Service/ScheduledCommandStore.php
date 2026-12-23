<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\Query;
use Doctrine\ORM\TransactionRequiredException;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Schedule\LockTimeout;
use Psr\Clock\ClockInterface;

/**
 * The only way the bundle reads and writes scheduled commands: it knows the configured entity class
 * ("scheduled_command_class") and entity manager ("doctrine_manager"), so it works with any entity class
 * and repository.
 *
 * The entity manager may be closed by a failing scheduled command; Doctrine resets it in place
 * (ManagerRegistry::resetManager()), so this service keeps working with the same instance.
 */
class ScheduledCommandStore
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

    public function getEntityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @return class-string<ScheduledCommandInterface>
     */
    public function getScheduledCommandClass(): string
    {
        return $this->scheduledCommandClass;
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }

    public function find(int $id): ?ScheduledCommandInterface
    {
        return $this->em->find($this->scheduledCommandClass, $id);
    }

    public function findByName(string $name): ?ScheduledCommandInterface
    {
        return $this->em->getRepository($this->scheduledCommandClass)->findOneBy(['name' => $name]);
    }

    /**
     * All commands: enabled ones first, then by priority (highest first).
     *
     * @param bool $includeDisabled false: only enabled commands (locked ones included)
     *
     * @return list<ScheduledCommandInterface>
     */
    public function findAll(bool $includeDisabled = true): array
    {
        return $this->em->getRepository($this->scheduledCommandClass)->findBy(
            $includeDisabled ? [] : ['disabled' => false],
            ['disabled' => 'ASC', 'priority' => 'DESC']
        );
    }

    /**
     * Find all enabled commands that are not locked, ordered by priority.
     *
     * @return ScheduledCommandInterface[]
     */
    public function findEnabledCommand(): array
    {
        return $this->em->getRepository($this->scheduledCommandClass)
            ->findBy(['disabled' => false, 'locked' => false], ['priority' => 'DESC']);
    }

    /**
     * Find all enabled, locked (running or crashed) commands, ordered by priority.
     *
     * @return ScheduledCommandInterface[]
     */
    public function findLockedCommand(): array
    {
        return $this->em->getRepository($this->scheduledCommandClass)
            ->findBy(['disabled' => false, 'locked' => true], ['priority' => 'DESC']);
    }

    /**
     * Find all enabled commands whose last execution failed (return code other than 0).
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
     * Find all enabled commands that are due (see CronSchedule), ordered by priority.
     * Commands with an invalid cron expression are skipped.
     *
     * @return ScheduledCommandInterface[]
     */
    public function findCommandsToExecute(): array
    {
        $now = $this->now();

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
     * Find all enabled commands whose cron expression is invalid or never matches a date (see CronSchedule::isValid()):
     * scheduler:execute skips them, they would never run.
     *
     * @return list<ScheduledCommandInterface>
     */
    public function findInvalidScheduleCommands(): array
    {
        return array_values(array_filter(
            $this->findAll(false),
            static fn (ScheduledCommandInterface $command): bool => !CronSchedule::isValid($command->getCronExpression())
        ));
    }

    /**
     * Find all failed and timed out (see LockTimeout) commands.
     *
     * @param int|false $lockTimeout seconds after which a locked command is timed out, false: locked commands never time out
     *
     * @return ScheduledCommandInterface[]
     */
    public function findFailedAndTimeoutCommands(int|false $lockTimeout = false): array
    {
        $failedCommands = $this->findFailedCommand();

        if (false !== $lockTimeout) {
            $now = $this->now();

            foreach ($this->findLockedCommand() as $lockedCommand) {
                if (LockTimeout::isExpired($lockedCommand, $lockTimeout, $now)) {
                    $failedCommands[] = $lockedCommand;
                }
            }
        }

        return $failedCommands;
    }

    /**
     * Get a command only if it's not locked, using pessimistic locking (SELECT ... FOR UPDATE).
     * Must be called inside a transaction, see ScheduledCommandLocker::acquire().
     *
     * @throws NonUniqueResultException
     * @throws TransactionRequiredException
     */
    public function getNotLockedCommand(ScheduledCommandInterface $command): ?ScheduledCommandInterface
    {
        $result = $this->em->createQueryBuilder()
            ->select('command')
            ->from($this->scheduledCommandClass, 'command')
            ->where('command.locked = false')
            ->andWhere('command.id = :id')
            ->setParameter('id', $command->getId())
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $result instanceof ScheduledCommandInterface ? $result : null;
    }

    /**
     * Reload the command with SELECT ... FOR UPDATE, locked or not, with its current values (also if it is managed
     * already). Must be called inside a transaction, see ScheduledCommandLocker::tryAcquire().
     */
    public function findForUpdate(ScheduledCommandInterface $command): ?ScheduledCommandInterface
    {
        $result = $this->em->createQueryBuilder()
            ->select('command')
            ->from($this->scheduledCommandClass, 'command')
            ->where('command.id = :id')
            ->setParameter('id', $command->getId())
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $result instanceof ScheduledCommandInterface ? $result : null;
    }

    public function save(ScheduledCommandInterface $command): void
    {
        $this->em->persist($command);
        $this->em->flush();
    }

    public function remove(ScheduledCommandInterface $command): void
    {
        $this->em->remove($command);
        $this->em->flush();
    }

    /**
     * Write the changes of the loaded commands.
     */
    public function flush(): void
    {
        $this->em->flush();
    }

    /**
     * Detach all loaded entities (e.g. between two scheduler runs).
     */
    public function clear(): void
    {
        $this->em->clear();
    }
}
