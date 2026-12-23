<?php

namespace Dukecity\CommandSchedulerBundle\Validator\Constraints;

use Cron\CronExpression as CronExpressionLib;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

class CronExpressionValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (null === $value || '' === $value) {
            return;
        }

        if (!is_string($value)) {
            $this->context->buildViolation('This value should be of type string.')
                ->addViolation();

            return;
        }

        if (!$constraint instanceof CronExpression) {
            return;
        }

        try {
            new CronExpressionLib($value);
        } catch (\InvalidArgumentException) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ string }}', $value)
                ->addViolation();

            return;
        }

        // parses, but could never run: scheduler:execute would skip it forever
        if (!CronSchedule::isValid($value)) {
            $this->context->buildViolation($constraint->neverMatchesMessage)
                ->setParameter('{{ string }}', $value)
                ->addViolation();
        }
    }
}
