<?php

namespace Dukecity\CommandSchedulerBundle\Exception;

/**
 * A scheduled command is not allowed by the CommandPolicy (dangerous, excluded or not included).
 */
class CommandNotAllowedException extends \RuntimeException
{
    public function __construct(private readonly string $commandName, ?\Throwable $previous = null)
    {
        parent::__construct(sprintf('The command "%s" is not allowed by the excluded/included commands configuration.', $commandName), 0, $previous);
    }

    public function getCommandName(): string
    {
        return $this->commandName;
    }
}
