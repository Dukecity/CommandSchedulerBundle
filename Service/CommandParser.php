<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\Descriptor\JsonDescriptor;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Lists and describes the console commands of the application that the CommandPolicy allows.
 *
 * @author Julien Guyon <julienguyon@hotmail.com>
 */
class CommandParser
{
    /** @deprecated since 7.0, use CommandPolicy::DANGEROUS_COMMANDS */
    public const array DANGEROUS_COMMANDS = CommandPolicy::DANGEROUS_COMMANDS;

    /** @deprecated since 7.0, use CommandPolicy::DANGEROUS_NAMESPACES */
    public const array DANGEROUS_NAMESPACES = CommandPolicy::DANGEROUS_NAMESPACES;

    public function __construct(
        private readonly CommandLoaderInterface $commandLoader,
        private readonly CommandPolicy $policy,
    ) {
    }

    public function getPolicy(): CommandPolicy
    {
        return $this->policy;
    }

    /**
     * @deprecated since 7.0, use CommandPolicy::isNamespacingValid()
     *
     * @param string[] $excludedNamespaces
     * @param string[] $includedNamespaces
     */
    public function isNamespacingValid(array $excludedNamespaces, array $includedNamespaces): bool
    {
        return CommandPolicy::isNamespacingValid($excludedNamespaces, $includedNamespaces);
    }

    /**
     * Get all available commands from symfony (allowed or not).
     *
     * @return string[] Command names
     */
    public function getAvailableCommands(): array
    {
        return $this->commandLoader->getNames();
    }

    /**
     * The allowed commands, grouped by namespace.
     *
     * @return array<string, array<string, string>> ["Namespace1" => ["Command1" => "Command1", "Command2" => "Command2"]]
     */
    public function getCommands(): array
    {
        $commandsList = [];

        foreach ($this->getAvailableCommands() as $commandName) {
            if (!$this->policy->isCommandAllowed($commandName)) {
                continue;
            }

            $namespaceId = explode(':', $commandName)[0];
            $commandsList[$namespaceId][$commandName] = $commandName;
        }

        return $commandsList;
    }

    /**
     * Get Details for all allowed commands.
     *
     * @return array<string, array<mixed>>
     *
     * @throws CommandNotFoundException if no command is allowed
     */
    public function getAllowedCommandDetails(): array
    {
        return $this->getCommandDetails($this->getAvailableCommands());
    }

    /**
     * @see CommandPolicy::isCommandAllowed()
     */
    public function isCommandAllowed(string $commandName): bool
    {
        return $this->policy->isCommandAllowed($commandName);
    }

    /**
     * Is the command-List wrapped in namespaces?
     *
     * @param array<string, array<string, string>>|array<string> $commands
     *
     * @return array<string>
     */
    public function reduceNamespacedCommands(array $commands): array
    {
        $commandsExtracted = [];

        foreach ($commands as $key => $entry) {
            if (is_array($entry)) {
                // Command-Listing with namespaces
                foreach ($entry as $cmd) {
                    $commandsExtracted[$cmd] = $cmd;
                }
            } else {
                $commandsExtracted[$key] = $entry;
            }
        }

        return $commandsExtracted;
    }

    /**
     * Get details for the given commands. Commands the policy doesn't allow are skipped.
     *
     * @param string[] $commands
     *
     * @return array<string, array<mixed>>
     *
     * @throws CommandNotFoundException if none of the commands exists and is allowed
     */
    public function getCommandDetails(array $commands): array
    {
        $result = [];
        $jsonDescriptor = new JsonDescriptor();

        foreach ($commands as $commandName) {
            if (!$this->policy->isCommandAllowed($commandName) || !$this->commandLoader->has($commandName)) {
                continue;
            }

            $buffer = new BufferedOutput();
            $jsonDescriptor->describe($buffer, $this->commandLoader->get($commandName));

            $details = json_decode($buffer->fetch(), true);
            if (is_array($details)) {
                $result[$commandName] = $details;
            }
        }

        if (0 === count($result)) {
            throw new CommandNotFoundException('Cannot find a command with this names');
        }

        return $result;
    }
}
