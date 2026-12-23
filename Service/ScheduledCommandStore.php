<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;

/**
 * The only way the bundle reads and writes scheduled commands: it knows the configured entity class
 * ("scheduled_command_class") and entity manager ("doctrine_manager"), so it works with any entity class
 * and repository.
 *
 * Persistence only: what is due is decided by DueCommands, the health check by SchedulerMonitor, locking by
 * ScheduledCommandLocker (see CronSchedule and LockTimeout for the rules).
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

    /**
     * Ids are stored in a 32-bit INTEGER column: a larger id (e.g. from a URL) can't exist. PostgreSQL would fail with
     * "out of range" instead of finding nothing.
     */
    public const int MAX_ID = 2147483647;

    public function find(int $id): ?ScheduledCommandInterface
    {
        if ($id < 1 || $id > self::MAX_ID) {
            return null;
        }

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
     * @return list<ScheduledCommandInterface>
     */
    public function findFailedCommand(): array
    {
        /** @var list<ScheduledCommandInterface> $commands */
        $commands = $this->em->createQueryBuilder()
            ->select('command')
            ->from($this->scheduledCommandClass, 'command')
            ->where('command.disabled = :disabled')
            ->andWhere('command.lastReturnCode != :lastReturnCode')
            ->setParameter('lastReturnCode', 0)
            ->setParameter('disabled', false)
            ->getQuery()
            ->getResult();

        return $commands;
    }

    /**
     * Reload the command with SELECT ... FOR UPDATE, locked or not, with its current values (also if it is managed
     * already). Must be called inside a transaction, see ScheduledCommandLocker::tryAcquire().
     * The only query of the store that locks rows.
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
