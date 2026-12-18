<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandCreatedEvent;
use Dukecity\CommandSchedulerBundle\Exception\InvalidScheduledCommandException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Creates and updates scheduled commands: every write path (GUI, scheduler:add, your own code) validates the
 * entity (cron expression, allowed command, log file name, unique name, ...) and dispatches the events.
 */
class ScheduledCommandManager
{
    public const string DUPLICATE_NAME_MESSAGE = 'A scheduled command with this name already exists.';

    public function __construct(
        private readonly ScheduledCommandStore $store,
        private readonly ValidatorInterface $validator,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * Validate the entity constraints; the name must be unique (for every entity class, not only the bundle's).
     */
    public function validate(ScheduledCommandInterface $command): ConstraintViolationListInterface
    {
        // "new": the UniqueEntity constraint of the bundle entity is only in this group
        $violations = $this->validator->validate($command, null, null === $command->getId() ? ['Default', 'new'] : ['Default']);

        $sameName = null === $command->getName() ? null : $this->store->findByName($command->getName());
        if (null !== $sameName && $sameName !== $command && !$this->hasViolationOn($violations, 'name')) {
            $violations->add(new ConstraintViolation(self::DUPLICATE_NAME_MESSAGE, null, [], $command, 'name', $command->getName()));
        }

        return $violations;
    }

    /**
     * Validate and store a new scheduled command, then dispatch SchedulerCommandCreatedEvent.
     *
     * @throws InvalidScheduledCommandException
     */
    public function create(ScheduledCommandInterface $command): void
    {
        if (null !== $command->getId()) {
            throw new \LogicException(sprintf('The scheduled command "%s" is already stored, use update().', $command->getName() ?? ''));
        }

        $this->assertValid($command);
        $this->store->save($command);

        $this->eventDispatcher->dispatch(new SchedulerCommandCreatedEvent($command));
    }

    /**
     * Validate and store the changes of a scheduled command.
     *
     * @throws InvalidScheduledCommandException
     */
    public function update(ScheduledCommandInterface $command): void
    {
        if (null === $command->getId()) {
            throw new \LogicException(sprintf('The scheduled command "%s" is not stored yet, use create().', $command->getName() ?? ''));
        }

        $this->assertValid($command);
        $this->store->save($command);
    }

    /**
     * @throws InvalidScheduledCommandException
     */
    private function assertValid(ScheduledCommandInterface $command): void
    {
        $violations = $this->validate($command);

        if (count($violations) > 0) {
            throw new InvalidScheduledCommandException($command, $violations);
        }
    }

    /**
     * E.g. the UniqueEntity constraint of the bundle entity already reported the duplicate name.
     */
    private function hasViolationOn(ConstraintViolationListInterface $violations, string $propertyPath): bool
    {
        foreach ($violations as $violation) {
            if ($violation->getPropertyPath() === $propertyPath) {
                return true;
            }
        }

        return false;
    }
}
