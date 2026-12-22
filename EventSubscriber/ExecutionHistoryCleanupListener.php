<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Doctrine\ORM\Event\PreRemoveEventArgs;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;

/**
 * Option "execution_history": removing a scheduled command (GUI, scheduler:remove, your own code) also removes its
 * execution history.
 */
final readonly class ExecutionHistoryCleanupListener
{
    public function __construct(private ExecutionHistory $history)
    {
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();

        if ($entity instanceof ScheduledCommandInterface && null !== $entity->getId()) {
            $this->history->removeFor($entity->getId());
        }
    }
}
