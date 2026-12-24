<?php

namespace Dukecity\CommandSchedulerBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * This is the class that validates and merges configuration from your app/config files.
 *
 * To learn more see {@link http://symfony.com/doc/current/cookbook/bundles/extension.html}
 */
class Configuration implements ConfigurationInterface
{
    /** The GUI loads everything from the own host, without inline scripts and styles (Bootstrap uses data: images). */
    public const string DEFAULT_CONTENT_SECURITY_POLICY = "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'self'";

    /**
     * {@inheritdoc}
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('dukecity_command_scheduler');

        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
                ->scalarNode('scheduled_command_class')
                    ->defaultValue('Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand')
                    ->info('The entity class to use for scheduled commands. Must implement ScheduledCommandInterface.')
                ->end()
                ->scalarNode('doctrine_manager')->defaultValue('default')->end()
                ->scalarNode('log_path')
                    ->info('Directory of the scheduled command log files, false: no log files. Keep it apart from the application logs: the log file name is chosen in the GUI ("prod.log" would write into the application log).')
                    ->defaultValue('%kernel.logs_dir%/command-scheduler')
                    ->validate()
                        ->always(self::normalizeLogPath(...))
                    ->end()
                ->end()
                ->scalarNode('pid_file')
                    ->info('PID file of the scheduler forked by scheduler:start without --blocking (deprecated, removed in 8.0) and stopped by scheduler:stop. Keep it out of shared directories like /tmp.')
                    ->defaultValue('%kernel.project_dir%/var/command-scheduler.pid')
                ->end()
                ->scalarNode('lock_timeout')
                    ->info('Seconds after which a locked (running) command is considered as timed out by the monitor and scheduler:unlock. false: locked commands never time out.')
                    ->defaultValue(false)
                    ->validate()
                        ->always(self::normalizeLockTimeout(...))
                    ->end()
                ->end()
                ->booleanNode('process_isolation')
                    ->info('Run every scheduled command in its own PHP process (requires symfony/process): a fatal error, exit() or memory leak of a command does not stop the scheduler.')
                    ->defaultFalse()
                ->end()
                ->scalarNode('console_path')
                    ->info('The console script used with "process_isolation".')
                    ->defaultValue('%kernel.project_dir%/bin/console')
                ->end()
                ->integerNode('process_timeout')
                    ->info('Seconds after which a command started with "process_isolation" is stopped (it fails with return code -1). null: no timeout.')
                    ->defaultNull()
                    ->min(1)
                ->end()
                ->arrayNode('symfony_scheduler')
                    ->info('Run the due scheduled commands with the Symfony Scheduler instead of a cron job or scheduler:start: "bin/console messenger:consume scheduler_<name>". Requires symfony/scheduler and symfony/messenger.')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('name')
                            ->info('Name of the schedule (transport "scheduler_<name>").')
                            ->defaultValue('command_scheduler')
                            ->cannotBeEmpty()
                            ->validate()
                                ->ifTrue(static fn (mixed $name): bool => !is_string($name) || 1 !== preg_match('/^[\w.-]+$/', $name))
                                ->thenInvalid('"symfony_scheduler.name" may only contain letters, digits, "_", "." and "-", got %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('scheduled_commands')
                    ->info('Scheduled commands defined in code, created and kept up to date by scheduler:sync (like #[AsScheduledCommand] on a console command), keyed by name.')
                    // the keys are the names of the scheduled commands: "nightly-report" must not become "nightly_report"
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('command')->isRequired()->cannotBeEmpty()->info('Console command, e.g. "app:report".')->end()
                            ->scalarNode('cron')->isRequired()->cannotBeEmpty()->info('Cron expression, e.g. "0 6 * * *".')->end()
                            ->scalarNode('arguments')->defaultValue('')->end()
                            ->integerNode('priority')->defaultValue(0)->end()
                            ->scalarNode('log_file')->defaultNull()->end()
                            ->arrayNode('tags')->scalarPrototype()->end()->end()
                            ->integerNode('timeout')->defaultNull()->min(1)->end()
                            ->booleanNode('catch_up')->defaultTrue()->end()
                            ->integerNode('retries')->defaultValue(0)->min(0)->max(100)->end()
                            ->integerNode('retry_delay')->defaultValue(60)->min(1)->end()
                            ->booleanNode('enabled')->defaultTrue()->info('The state of a new scheduled command: the sync never enables or disables an existing one.')->end()
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('register_migrations')
                    ->info('Register the migrations of the bundle tables with DoctrineMigrationsBundle (doctrine:migrations:migrate creates or completes them). Requires doctrine/doctrine-migrations-bundle.')
                    ->defaultFalse()
                ->end()
                ->arrayNode('execution_history')
                    ->info('Store every execution (start, end, status, return code, error message, host, end of the output) in the table "scheduled_command_execution": shown in the GUI and by scheduler:history. Create the table (migration) before enabling it.')
                    ->canBeEnabled()
                    ->children()
                        ->integerNode('keep')
                            ->info('Executions kept per scheduled command, older ones are removed.')
                            ->defaultValue(100)
                            ->min(1)
                        ->end()
                        ->integerNode('output_length')
                            ->info('Characters of the end of the output stored with each execution (also without a log file), 0: none. Shown in the GUI, by scheduler:history --output and by the API.')
                            ->defaultValue(4000)
                            ->min(0)
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('ping_back')->defaultValue(true)->end()
                ->booleanNode('ping_back_failed')->defaultValue(true)->end()
                ->booleanNode('ping_back_async')
                    ->info('Send the ping backs with Symfony Messenger (route Dukecity\\CommandSchedulerBundle\\PingBack\\PingBackMessage to an asynchronous transport) instead of during the scheduler run.')
                    ->defaultValue(false)
                ->end()
                ->booleanNode('ping_back_allow_private_network')
                    ->info('Allow ping back URLs to target private/internal networks (localhost, 10.0.0.0/8, 169.254.169.254, ...). Disabled to prevent SSRF.')
                    ->defaultValue(false)
                ->end()
                ->scalarNode('access_role')
                    ->info('Role required by every page and API endpoint of the bundle except /command-scheduler/api/v2/monitor (requires symfony/security-bundle). null: no check by the bundle, only the access_control rules of the application protect the GUI.')
                    ->defaultValue('ROLE_ADMIN')
                    ->validate()
                        ->ifTrue(static fn (mixed $role): bool => null !== $role && (!is_string($role) || '' === trim($role)))
                        ->thenInvalid('"access_role" must be a role name like "ROLE_ADMIN" or null, got %s.')
                    ->end()
                ->end()
                ->scalarNode('content_security_policy')
                    ->info('Content-Security-Policy header of the GUI pages, unless the application sets one itself. Change it if the assets come from another host (CDN) or your template overrides use inline scripts. null: only "frame-ancestors \'self\'" (clickjacking).')
                    ->defaultValue(self::DEFAULT_CONTENT_SECURITY_POLICY)
                    ->validate()
                        ->ifTrue(static fn (mixed $policy): bool => null !== $policy && (!is_string($policy) || '' === trim($policy)))
                        ->thenInvalid('"content_security_policy" must be a policy or null, got %s.')
                    ->end()
                ->end()
                ->booleanNode('monitor_endpoint_details')
                    ->info('/command-scheduler/api/v2/monitor also returns name, command, tags and state of the failed commands. Disabled: only the number of failed commands (the endpoint is often exposed to external uptime checks).')
                    ->defaultValue(false)
                ->end()
                ->arrayNode('monitor_mail')
                    ->defaultValue([])
                    ->prototype('scalar')->end()
                ->end()
                ->scalarNode('monitor_mail_subject')
                    ->info('Subject of the monitoring mail, placeholders: 1st %s = hostname, 2nd %s = date')
                    ->defaultValue('cronjob monitoring %%s, %%s')
                ->end()
                ->arrayNode('failure_notification')
                    ->info('Send a notification (symfony/notifier) right after a scheduled command failed (after its last retry), instead of waiting for scheduler:monitor.')
                    ->canBeEnabled()
                    ->children()
                        ->arrayNode('recipients')
                            ->info('E-mail addresses, default: "monitor_mail".')
                            ->scalarPrototype()->end()
                        ->end()
                        ->arrayNode('channels')
                            ->info('Notifier channels, e.g. ["email", "chat/slack"]. Empty: the channel policy of the notifier for the importance "high".')
                            ->scalarPrototype()->end()
                            ->defaultValue(['email'])
                        ->end()
                        ->scalarNode('subject')
                            ->info('Placeholders: {name}, {command}, {status}, {host}.')
                            ->defaultValue('Scheduled command "{name}" failed on {host}')
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('send_ok')
                    ->info('scheduler:monitor also sends a mail if no command failed')
                    ->defaultValue(false)
                ->end()
                ->variableNode('excluded_command_namespaces')
                    ->defaultValue([])
                    ->validate()
                        ->always(self::normalizeList(...))
                    ->end()
                ->end()
                ->variableNode('included_command_namespaces')
                    ->defaultValue([])
                    ->validate()
                        ->always(self::normalizeList(...))
                    ->end()
                ->end()
                ->booleanNode('allow_dangerous_commands')
                    ->info('Allow scheduling commands with direct database / secrets / file system access or that destroy data (doctrine:query:sql, doctrine:schema:update, error:dump, session:clear, mailer:test, secrets:*, make:*, ..., see CommandPolicy::DANGEROUS_COMMANDS). Anyone with access to the GUI could run them.')
                    ->defaultValue(false)
                ->end()
                ->variableNode('allowed_dangerous_commands')
                    ->info('Allow single dangerous commands instead of all of them ("allow_dangerous_commands"), e.g. ["assets:install"]. Exact names, no namespaces. With "included_commands" / "included_command_namespaces" they have to be listed there as well.')
                    ->defaultValue([])
                    ->validate()
                        ->always(self::normalizeList(...))
                    ->end()
                ->end()
                ->variableNode('included_commands')
                    ->info('Allow list of command names, e.g. ["app:report", "cache:pool:prune"]. If set, only these commands (and those of "included_command_namespaces") can be scheduled. Dangerous commands still need "allowed_dangerous_commands" or "allow_dangerous_commands".')
                    ->defaultValue([])
                    ->validate()
                        ->always(self::normalizeList(...))
                    ->end()
                ->end()
                ->variableNode('excluded_commands')
                    ->info('Command names hidden in the UI and API, e.g. ["cache:clear", "doctrine:schema:drop"]. Can be combined with the namespace options.')
                    ->defaultValue([])
                    ->validate()
                        ->always(self::normalizeList(...))
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }

    /**
     * false / null / 0 disable the timeout, otherwise a positive number of seconds (also as string, e.g. from an env var).
     * Never let false reach an int parameter: it would silently become a timeout of 0 seconds.
     */
    private static function normalizeLockTimeout(mixed $value): int|false
    {
        if (null === $value || false === $value || 0 === $value || '0' === $value || '' === $value) {
            return false;
        }

        if ((is_int($value) && $value > 0) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }

        throw new \InvalidArgumentException(sprintf('"lock_timeout" must be false or a positive number of seconds, got %s.', get_debug_type($value)));
    }

    /**
     * false / null / '' disable the log files ('').
     */
    private static function normalizeLogPath(mixed $value): string
    {
        if (null === $value || false === $value || '' === $value) {
            return '';
        }

        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf('"log_path" must be a directory or false, got %s.', get_debug_type($value)));
        }

        return $value;
    }

    /**
     * Accept null, a comma separated string or an array.
     *
     * @return string[]
     */
    private static function normalizeList(mixed $value): array
    {
        if (null === $value) {
            return [];
        }

        if (is_string($value)) {
            return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => '' !== $v));
        }

        return array_values(array_filter(array_map(
            static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '',
            (array) $value
        ), static fn (string $v): bool => '' !== $v));
    }
}
