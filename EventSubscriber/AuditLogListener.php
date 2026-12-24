<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * Audit log: who created, changed, enabled, disabled, unlocked, removed or requested the execution of a scheduled
 * command. A Doctrine listener, so it covers every write path (GUI, console commands, EasyAdmin, your own code).
 *
 * The state the scheduler writes with every run (lock, last execution, return code, retries) is not logged. Of a change
 * only the names of the fields are logged: arguments and ping back URLs can contain secrets.
 *
 * Log channel "command_scheduler_audit" (with symfony/monolog-bundle), level "notice".
 */
final class AuditLogListener
{
    /** Fields written by the scheduler, or logged as an action of their own. */
    private const array IGNORED_FIELDS = [
        'version', 'createdAt', 'lastExecution', 'lastReturnCode', 'retryCount', 'retryAt',
        'locked', 'executeImmediately', 'disabled',
    ];

    /** @var list<array{string, ScheduledCommandInterface, list<string>}> logged when the flush succeeded */
    private array $pending = [];

    /**
     * @param TokenStorageInterface|null $tokenStorage null: without symfony/security-bundle, the user is unknown
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ScheduledCommandLocker $locker,
        private readonly RequestStack $requestStack,
        private readonly ?TokenStorageInterface $tokenStorage = null,
    ) {
    }

    /**
     * Forget the changes of a flush that failed.
     */
    public function preFlush(): void
    {
        $this->pending = [];
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->add('created', $args->getObject());
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $this->add('removed', $args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $command = $args->getObject();
        if (!$command instanceof ScheduledCommandInterface) {
            return;
        }

        $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($command);

        $fields = array_values(array_diff(array_keys($changes), self::IGNORED_FIELDS));
        if ([] !== $fields) {
            $this->add('updated', $command, $fields);
        }
        if (isset($changes['disabled'])) {
            $this->add($command->isDisabled() ? 'disabled' : 'enabled', $command);
        }
        // reset by the scheduler when the run starts
        if (isset($changes['executeImmediately']) && $command->isExecuteImmediately()) {
            $this->add('execution requested', $command);
        }
        // the scheduler unlocks the command after every run
        if (isset($changes['locked']) && !$command->isLocked() && !$this->locker->isReleasing()) {
            $this->add('unlocked', $command);
        }
    }

    public function postFlush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as [$action, $command, $fields]) {
            $this->logger->notice('Scheduled command '.$action, [
                'action' => $action,
                'name' => $command->getName(),
                'command' => $command->getCommand(),
                ...([] !== $fields ? ['fields' => $fields] : []),
                ...$this->getActor(),
            ]);
        }
    }

    /**
     * @param list<string> $fields
     */
    private function add(string $action, object $command, array $fields = []): void
    {
        if ($command instanceof ScheduledCommandInterface) {
            $this->pending[] = [$action, $command, $fields];
        }
    }

    /**
     * @return array{source: string, user: string|null, impersonator?: string}
     */
    private function getActor(): array
    {
        $token = $this->tokenStorage?->getToken();

        return [
            'source' => null === $this->requestStack->getCurrentRequest() ? 'console' : 'web',
            'user' => $token?->getUserIdentifier(),
            ...($token instanceof SwitchUserToken ? ['impersonator' => $token->getOriginalToken()->getUserIdentifier()] : []),
        ];
    }
}
