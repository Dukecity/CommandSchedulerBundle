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
                    ->info('Directory of the scheduled command log files. Keep it apart from the application logs: the log file name is chosen in the GUI ("prod.log" would write into the application log).')
                    ->defaultValue('%kernel.logs_dir%/command-scheduler')
                ->end()
                ->scalarNode('pid_file')
                    ->info('PID file of the scheduler daemon (scheduler:start / scheduler:stop). Keep it out of shared directories like /tmp.')
                    ->defaultValue('%kernel.project_dir%/var/command-scheduler.pid')
                ->end()
                ->scalarNode('lock_timeout')->defaultValue(false)->end()
                ->scalarNode('ping_back_provider')->defaultValue(null)->end()
                ->booleanNode('ping_back')->defaultValue(true)->end()
                ->booleanNode('ping_back_failed')->defaultValue(true)->end()
                ->booleanNode('ping_back_allow_private_network')
                    ->info('Allow ping back URLs to target private/internal networks (localhost, 10.0.0.0/8, 169.254.169.254, ...). Disabled to prevent SSRF.')
                    ->defaultValue(false)
                ->end()
                ->booleanNode('monitor_endpoint_details')
                    ->info('/command-scheduler/monitor also returns name, command, tags and state of the failed commands. Disabled: only the number of failed commands (the endpoint is often exposed to external uptime checks).')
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
                    ->info('Allow scheduling commands with direct database / secrets / code generation access (doctrine:query:sql, doctrine:schema:drop, secrets:*, make:*, ...). Anyone with access to the GUI could run them.')
                    ->defaultValue(false)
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
