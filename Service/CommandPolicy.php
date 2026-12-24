<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Dukecity\CommandSchedulerBundle\Exception\CommandNotAllowedException;

/**
 * Which console commands may be scheduled and executed: the dangerous commands, "excluded_commands",
 * "excluded_command_namespaces", "included_command_namespaces", "included_commands",
 * "allow_dangerous_commands" and "allowed_dangerous_commands".
 *
 * Used by the GUI (command select), the API, the AllowedCommand constraint (any write path) and scheduler:execute.
 * Immutable: the configuration can't be relaxed at runtime.
 */
class CommandPolicy
{
    /**
     * Commands that give whoever can schedule them (GUI / API users) direct access to the database, secrets or the
     * file system, destroy data or disrupt the application / the scheduler itself.
     * Always excluded unless "allow_dangerous_commands" is enabled or the command is listed in
     * "allowed_dangerous_commands", independent of "excluded_commands".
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
        'translation:pull', // --force overwrites the local translation files
        'translation:extract', // --force --clean rewrites the local translation files
        'messenger:failed:remove', // --all --force deletes every failed message
        // print the values of secrets and environment variables into the log file / execution history
        'debug:container', // --env-vars
        'debug:config', // --resolve-env
        'debug:dotenv',
        // sends a mail with any sender, recipient and content
        'mailer:test',
        // change the configuration / code of the application
        'dotenv:dump', // writes .env.local.php: "dotenv:dump dev" switches production to the dev environment
        'importmap:require', // adds remote JavaScript packages to importmap.php / assets/vendor
        'importmap:remove',
        'importmap:update',
        'doctrine:migrations:diff', // write migration classes (PHP code)
        'doctrine:migrations:generate',
        'doctrine:migrations:dump-schema',
        // arbitrary file system access: "error:dump <path> --force" removes <path> recursively
        'error:dump',
        'assets:install', // writes into any directory
        // logs out every user
        'session:clear',
        // never return: they keep scheduler:execute locked, no other scheduled command runs any more
        'server:dump',
        'server:log',
        // forking / stopping the scheduler daemon from inside scheduler:execute
        'scheduler:start',
        'scheduler:stop',
        // a scheduled command must not manage other scheduled commands: scheduler:add bypasses the form validation,
        // scheduler:unlock unlocks running commands (parallel execution), ...
        'scheduler:add',
        'scheduler:remove',
        'scheduler:delete',
        'scheduler:disable',
        'scheduler:enable',
        'scheduler:unlock',
        'scheduler:execute',
        'scheduler:execute-immediately',
        'scheduler:sync',
    ];

    /**
     * Namespaces that read/write secrets or generate PHP code. Always excluded, with the same exceptions as DANGEROUS_COMMANDS.
     */
    public const array DANGEROUS_NAMESPACES = [
        'secrets',
        'make',
    ];

    /**
     * @param string[] $excludedNamespaces
     * @param string[] $includedNamespaces
     * @param string[] $excludedCommands         command names that are never allowed
     * @param string[] $includedCommands         allow list of command names (adds up with $includedNamespaces)
     * @param string[] $allowedDangerousCommands dangerous commands that are allowed anyway (exact names)
     *
     * @throws \InvalidArgumentException if excluded and included namespaces are combined
     */
    public function __construct(
        private readonly array $excludedNamespaces = [],
        private readonly array $includedNamespaces = [],
        private readonly array $excludedCommands = [],
        private readonly bool $allowDangerousCommands = false,
        private readonly array $includedCommands = [],
        private readonly array $allowedDangerousCommands = [],
    ) {
        if (!self::isNamespacingValid($excludedNamespaces, $includedNamespaces)) {
            throw new \InvalidArgumentException('Cannot combine excludedNamespaces with includedNamespaces');
        }
    }

    /**
     * There could be only whitelisting or blacklisting of namespaces.
     *
     * @param string[] $excludedNamespaces
     * @param string[] $includedNamespaces
     */
    public static function isNamespacingValid(array $excludedNamespaces, array $includedNamespaces): bool
    {
        return [] === $excludedNamespaces || [] === $includedNamespaces;
    }

    /**
     * Exclusions and the dangerous commands always win over the allow lists.
     */
    public function isCommandAllowed(string $commandName): bool
    {
        if (in_array($commandName, $this->excludedCommands, true)) {
            return false;
        }

        $namespaceId = explode(':', $commandName)[0];

        if (!$this->allowDangerousCommands
            && !in_array($commandName, $this->allowedDangerousCommands, true)
            && (in_array($commandName, self::DANGEROUS_COMMANDS, true) || in_array($namespaceId, self::DANGEROUS_NAMESPACES, true))
        ) {
            return false;
        }

        if (in_array($namespaceId, $this->excludedNamespaces, true)) {
            return false;
        }

        // allow lists: included_commands and included_command_namespaces add up
        if ([] !== $this->includedNamespaces || [] !== $this->includedCommands) {
            return in_array($namespaceId, $this->includedNamespaces, true)
                || in_array($commandName, $this->includedCommands, true);
        }

        return true;
    }

    /**
     * @param string ...$commandNames e.g. the scheduled name and the name it resolves to (abbreviation, alias)
     *
     * @throws CommandNotAllowedException
     */
    public function assertCommandAllowed(string ...$commandNames): void
    {
        foreach (array_unique($commandNames) as $commandName) {
            if (!$this->isCommandAllowed($commandName)) {
                throw new CommandNotAllowedException($commandName);
            }
        }
    }
}
