<?php

namespace Dukecity\CommandSchedulerBundle\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * The console command must exist (exact name, as offered in the GUI) and be allowed by the CommandPolicy (dangerous
 * commands, excluded / included commands and namespaces). Checked on every write path (GUI, scheduler:add,
 * EasyAdmin, ...), not only in the command select.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class AllowedCommand extends Constraint
{
    public string $message = 'The command "{{ command }}" is not allowed by the excluded/included commands configuration.';

    public string $notFoundMessage = 'The command "{{ command }}" does not exist.';
}
