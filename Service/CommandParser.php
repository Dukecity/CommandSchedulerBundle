<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\Descriptor\JsonDescriptor;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Class CommandParser.
 *
 * @author Julien Guyon <julienguyon@hotmail.com>
 */
class CommandParser
{
    /**
     * Commands that give whoever can schedule them (GUI / API users) direct access to the database, secrets or the
     * file system, destroy data or disrupt the application / the scheduler itself.
     * Always excluded unless "allow_dangerous_commands" is enabled, independent of "excluded_commands".
     */
    public const array DANGEROUS_COMMANDS = [
        // arbitrary SQL / DQL
        'dbal:run-sql',
        'doctrine:query:sql',
        'doctrine:query:dql',
        // drop / overwrite data
        'doctrine:database:drop',
        'doctrine:schema:drop',
        'doctrine:schema:update', // --force --complete drops every unmapped table
        'doctrine:fixtures:load',
        'doctrine:migrations:migrate', // "first" / "prev" migrate down
        'doctrine:migrations:execute', // --down
        'doctrine:migrations:rollup',
        'doctrine:migrations:version', // --delete --all rewrites the migration history
        'translation:push', // --force --delete-missing deletes translations at the provider
        // arbitrary file system access: "error:dump <path> --force" removes <path> recursively
        'error:dump',
        // logs out every user
        'session:clear',
        // forking / stopping the scheduler daemon from inside scheduler:execute
        'scheduler:start',
        'scheduler:stop',
    ];

    /**
     * Namespaces that read/write secrets or generate PHP code. Always excluded unless "allow_dangerous_commands" is enabled.
     */
    public const array DANGEROUS_NAMESPACES = [
        'secrets',
        'make',
    ];

    /**
     * @param string[] $excludedNamespaces
     * @param string[] $includedNamespaces
     * @param string[] $excludedCommands   Command names hidden in the UI and API
     */
    public function __construct(private readonly KernelInterface $kernel,
        private array $excludedNamespaces = [],
        private array $includedNamespaces = [],
        private array $excludedCommands = [],
        private readonly bool $allowDangerousCommands = false)
    {
        if (!$this->isNamespacingValid($excludedNamespaces, $includedNamespaces)) {
            throw new \InvalidArgumentException('Cannot combine excludedNamespaces with includedNamespaces');
        }
    }

    /**
     * There could be only whitelisting or blacklisting.
     *
     * @param string[] $excludedNamespaces
     * @param string[] $includedNamespaces
     */
    public function isNamespacingValid(array $excludedNamespaces, array $includedNamespaces): bool
    {
        return !(
            count($excludedNamespaces) > 0
            && count($includedNamespaces) > 0
        );
    }

    /**
     * @param string[] $namespaces
     */
    public function setExcludedNamespaces(array $namespaces = []): void
    {
        $this->excludedNamespaces = $namespaces;
    }

    /**
     * @param string[] $namespaces
     */
    public function setIncludedNamespaces(array $namespaces = []): void
    {
        $this->includedNamespaces = $namespaces;
    }

    /**
     * @param string[] $commands Command names
     */
    public function setExcludedCommands(array $commands = []): void
    {
        $this->excludedCommands = $commands;
    }

    /**
     * Get all available commands from symfony.
     *
     * @return string[] Command names
     */
    public function getAvailableCommands(): array
    {
        return $this->getCommandLoader()->getNames();
    }

    private function getCommandLoader(): CommandLoaderInterface
    {
        $commandLoader = $this->kernel->getContainer()->get('console.command_loader');

        if (!$commandLoader instanceof CommandLoaderInterface) {
            throw new \LogicException('The service "console.command_loader" must implement '.CommandLoaderInterface::class.'.');
        }

        return $commandLoader;
    }

    /**
     * Execute the console command "list" and parse the output to have all available command.
     *
     * @return array<string, array<string, string>> ["Namespace1" => ["Command1" => "Command1", "Command2" => "Command2"]]
     *
     * @throws \InvalidArgumentException
     */
    public function getCommands(): array
    {
        if (!$this->isNamespacingValid($this->excludedNamespaces, $this->includedNamespaces)) {
            throw new \InvalidArgumentException('Cannot combine excludedNamespaces with includedNamespaces');
        }

        return $this->extractCommands($this->getAvailableCommands());
    }

    /**
     * Get Details for the commands, for the allowed Namespaces.
     *
     * @return array<string, array<mixed>>
     *
     * @throws \Exception
     */
    public function getAllowedCommandDetails(): array
    {
        return $this->getCommandDetails($this->getAvailableCommands());
    }

    /**
     * Is the command allowed by the dangerous commands list, the configured excluded commands and excluded/included namespaces?
     */
    public function isCommandAllowed(string $commandName): bool
    {
        if (in_array($commandName, $this->excludedCommands, true)) {
            return false;
        }

        $namespaceId = explode(':', $commandName)[0];

        if (!$this->allowDangerousCommands
            && (in_array($commandName, self::DANGEROUS_COMMANDS, true) || in_array($namespaceId, self::DANGEROUS_NAMESPACES, true))
        ) {
            return false;
        }

        if (count($this->excludedNamespaces) > 0 && in_array($namespaceId, $this->excludedNamespaces, true)) {
            return false;
        }

        if (count($this->includedNamespaces) > 0 && !in_array($namespaceId, $this->includedNamespaces, true)) {
            return false;
        }

        return true;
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
        if (0 === count($commands)) {
            return [];
        }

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
     * Get details for the given commands. Commands outside the allowed namespaces are skipped.
     *
     * @param string[] $commands
     *
     * @return array<string, array<mixed>>
     *
     * @throws \Exception
     */
    public function getCommandDetails(array $commands): array
    {
        $result = [];

        $commandLoader = $this->getCommandLoader();
        $jsonDescriptor = new JsonDescriptor();

        foreach ($commands as $commandName) {
            if (!$this->isCommandAllowed($commandName) || !$commandLoader->has($commandName)) {
                continue;
            }

            $command = $commandLoader->get($commandName);

            $buffer = new BufferedOutput();
            $jsonDescriptor->describe($buffer, $command);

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

    /**
     * Extract an array of available Symfony commands from the JSON output.
     *
     * @param string[] $commands Command names
     *
     * @return array<string, array<string, string>> ["Namespace" => ["Command" => "Command"]]
     */
    private function extractCommands(array $commands): array
    {
        $commandsList = [];

        foreach ($commands as $commandName) {
            // Blacklisting and Whitelisting
            if (!$this->isCommandAllowed($commandName)) {
                continue;
            }

            $namespaceId = explode(':', $commandName)[0];
            $commandsList[$namespaceId][$commandName] = $commandName;
        }

        return $commandsList;
    }
}
