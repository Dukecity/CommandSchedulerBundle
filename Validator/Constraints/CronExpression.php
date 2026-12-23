<?php

namespace Dukecity\CommandSchedulerBundle\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * @Annotation
 */
#[\Attribute] class CronExpression extends Constraint
{
    /**
     * Constraint error message.
     */
    public string $message = 'The string "{{ string }}" is not a valid cron expression.';

    /**
     * The expression parses, but never matches a date (e.g. "0 0 30 2 *", February 30th).
     */
    public string $neverMatchesMessage = 'The cron expression "{{ string }}" never matches a date.';
}
