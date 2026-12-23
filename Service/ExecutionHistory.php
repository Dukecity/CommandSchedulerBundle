<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\History\ScheduledCommandExecution;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;

/**
 * The executions of the scheduled commands (option "execution_history"): CommandSchedulerExecution records every
 * run, only the latest "keep" entries of each command are kept.
 *
 * Uses the entity manager of the scheduled commands ("doctrine_manager").
 */
class ExecutionHistory
{
    /**
     * @param int $keep         entries kept per scheduled command, older ones are removed when a new one is recorded
     * @param int $outputLength characters of the end of the output stored with each execution, 0: none
     */
    public function __construct(
        private readonly ScheduledCommandStore $store,
        private readonly int $keep = 100,
        private readonly ?string $hostname = null,
        private readonly int $outputLength = 0,
    ) {
        if ($keep < 1) {
            throw new \InvalidArgumentException('The execution history must keep at least one entry per command.');
        }

        if ($outputLength < 0) {
            throw new \InvalidArgumentException('The output length of the execution history must not be negative.');
        }
    }

    /**
     * Characters of the end of the output stored with each execution (option "execution_history.output_length"), 0:
     * none.
     */
    public function getOutputLength(): int
    {
        return $this->outputLength;
    }

    /**
     * Store an execution (with the end of its output, see TailOutput) and remove the entries of the command beyond
     * "keep".
     */
    public function record(ScheduledCommandInterface $scheduledCommand, ExecutionResult $result, ExecutionProfile $profile, ?string $output = null): ScheduledCommandExecution
    {
        $execution = ScheduledCommandExecution::fromResult(
            $scheduledCommand,
            $result,
            $profile,
            $this->hostname ?? (gethostname() ?: null),
            $output,
        );

        $em = $this->em();
        $em->persist($execution);
        $em->flush();
        // don't keep the entries of every run in memory (scheduler daemon)
        $em->detach($execution);

        $this->prune($execution->getScheduledCommandId());

        return $execution;
    }

    /**
     * The latest executions, newest first.
     *
     * @param int|null $scheduledCommandId null: of all commands
     *
     * @return list<ScheduledCommandExecution>
     */
    public function findLatest(?int $scheduledCommandId = null, int $limit = 50): array
    {
        $qb = $this->em()->createQueryBuilder()
            ->select('execution')
            ->from(ScheduledCommandExecution::class, 'execution')
            ->orderBy('execution.id', \SortDirection::Descending)
            ->setMaxResults(max(1, $limit));

        if (null !== $scheduledCommandId) {
            $qb->where('execution.scheduledCommandId = :id')->setParameter('id', $scheduledCommandId);
        }

        /** @var list<ScheduledCommandExecution> $executions */
        $executions = $qb->getQuery()->getResult();

        return $executions;
    }

    /**
     * Remove all entries of a scheduled command.
     *
     * @return int the number of removed entries
     */
    public function removeFor(int $scheduledCommandId): int
    {
        $removed = $this->em()->createQueryBuilder()
            ->delete(ScheduledCommandExecution::class, 'execution')
            ->where('execution.scheduledCommandId = :id')
            ->setParameter('id', $scheduledCommandId)
            ->getQuery()
            ->execute();

        return is_int($removed) ? $removed : 0;
    }

    /**
     * Keep only the latest "keep" entries of a scheduled command.
     *
     * @return int the number of removed entries
     */
    public function prune(int $scheduledCommandId): int
    {
        $em = $this->em();

        // the newest entry that is too old: it and every older one are removed
        $oldest = $em->createQueryBuilder()
            ->select('execution.id')
            ->from(ScheduledCommandExecution::class, 'execution')
            ->where('execution.scheduledCommandId = :id')
            ->setParameter('id', $scheduledCommandId)
            ->orderBy('execution.id', \SortDirection::Descending)
            ->setFirstResult($this->keep)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (!is_array($oldest) || !isset($oldest['id'])) {
            return 0;
        }

        $removed = $em->createQueryBuilder()
            ->delete(ScheduledCommandExecution::class, 'execution')
            ->where('execution.scheduledCommandId = :id')
            ->andWhere('execution.id <= :oldest')
            ->setParameter('id', $scheduledCommandId)
            ->setParameter('oldest', $oldest['id'])
            ->getQuery()
            ->execute();

        return is_int($removed) ? $removed : 0;
    }

    private function em(): EntityManagerInterface
    {
        return $this->store->getEntityManager();
    }
}
