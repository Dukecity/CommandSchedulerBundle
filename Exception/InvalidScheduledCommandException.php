<?php

namespace Dukecity\CommandSchedulerBundle\Exception;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * A scheduled command was not saved because it is invalid.
 */
class InvalidScheduledCommandException extends \InvalidArgumentException
{
    public function __construct(
        private readonly ScheduledCommandInterface $scheduledCommand,
        private readonly ConstraintViolationListInterface $violations,
    ) {
        parent::__construct(sprintf('The scheduled command "%s" is invalid: %s', $scheduledCommand->getName(), implode(' ', self::messages($violations))));
    }

    /**
     * "property: message" for every violation.
     *
     * @return list<string>
     */
    public static function messages(ConstraintViolationListInterface $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = ('' !== $violation->getPropertyPath() ? $violation->getPropertyPath().': ' : '').$violation->getMessage();
        }

        return $messages;
    }

    public function getScheduledCommand(): ScheduledCommandInterface
    {
        return $this->scheduledCommand;
    }

    public function getViolations(): ConstraintViolationListInterface
    {
        return $this->violations;
    }
}
