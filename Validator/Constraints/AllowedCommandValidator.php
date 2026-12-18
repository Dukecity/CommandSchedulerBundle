<?php

namespace Dukecity\CommandSchedulerBundle\Validator\Constraints;

use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class AllowedCommandValidator extends ConstraintValidator
{
    /**
     * Both are null outside the bundle's container (e.g. a validator built in a unit test): nothing to check against,
     * scheduler:execute still enforces the policy.
     */
    public function __construct(
        private readonly ?CommandPolicy $policy = null,
        private readonly ?CommandLoaderInterface $commandLoader = null,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof AllowedCommand) {
            throw new UnexpectedTypeException($constraint, AllowedCommand::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!is_string($value)) {
            throw new UnexpectedTypeException($value, 'string');
        }

        if (null !== $this->policy && !$this->policy->isCommandAllowed($value)) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ command }}', $value)
                ->addViolation();

            return;
        }

        if (null !== $this->commandLoader && !$this->commandLoader->has($value)) {
            $this->context->buildViolation($constraint->notFoundMessage)
                ->setParameter('{{ command }}', $value)
                ->addViolation();
        }
    }
}
