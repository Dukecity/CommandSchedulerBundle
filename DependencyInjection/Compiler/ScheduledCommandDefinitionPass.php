<?php

namespace Dukecity\CommandSchedulerBundle\DependencyInjection\Compiler;

use Dukecity\CommandSchedulerBundle\Sync\ScheduledCommandSynchronizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Collects the scheduled commands defined in code for ScheduledCommandSynchronizer: the option "scheduled_commands"
 * and the #[AsScheduledCommand] attributes (service tag "dukecity_command_scheduler.scheduled_command").
 */
final class ScheduledCommandDefinitionPass implements CompilerPassInterface
{
    public const string TAG = 'dukecity_command_scheduler.scheduled_command';
    public const string PARAMETER = 'dukecity_command_scheduler.scheduled_commands';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(ScheduledCommandSynchronizer::class)) {
            return;
        }

        $definitions = [];

        /** @var array<string, array<string, mixed>> $configured */
        $configured = $container->hasParameter(self::PARAMETER) ? $container->getParameter(self::PARAMETER) : [];
        foreach ($configured as $name => $values) {
            $definitions[$name] = ['name' => $name] + $values;
        }

        foreach ($container->findTaggedServiceIds(self::TAG) as $serviceId => $tags) {
            $commandName = $this->commandName($container->getDefinition($serviceId), $serviceId, $container);

            foreach (array_filter($tags, is_array(...)) as $attributes) {
                $name = $attributes['name'] ?? null;
                $name = is_string($name) && '' !== $name ? $name : $commandName;

                if (isset($definitions[$name])) {
                    throw new InvalidArgumentException(sprintf('The scheduled command "%s" is defined twice (#[AsScheduledCommand] on "%s" and another definition): give each one a unique "name".', $name, $serviceId));
                }

                $definitions[$name] = ['command' => $commandName] + $attributes;
                $definitions[$name]['name'] = $name;
            }
        }

        $container->getDefinition(ScheduledCommandSynchronizer::class)->setArgument(3, array_values($definitions));
    }

    /**
     * The name of the console command: from its "console.command" tag (#[AsCommand], autoconfigured) or its
     * #[AsCommand] attribute.
     */
    private function commandName(Definition $definition, string $serviceId, ContainerBuilder $container): string
    {
        foreach (array_filter($definition->getTag('console.command'), is_array(...)) as $attributes) {
            $command = $attributes['command'] ?? null;
            if (is_string($command) && '' !== $command) {
                return self::firstName($command);
            }
        }

        $class = $container->getReflectionClass($definition->getClass() ?? $serviceId, false);
        $attribute = $class?->getAttributes(AsCommand::class)[0] ?? null;

        if (null === $attribute) {
            throw new InvalidArgumentException(sprintf('#[AsScheduledCommand] on "%s" needs a console command with #[AsCommand].', $serviceId));
        }

        return self::firstName($attribute->newInstance()->name);
    }

    /**
     * "app:report|app:rep" (aliases) or "|app:report" (hidden): the first name.
     */
    private static function firstName(string $names): string
    {
        foreach (explode('|', $names) as $name) {
            if ('' !== $name) {
                return $name;
            }
        }

        throw new InvalidArgumentException(sprintf('Invalid console command name "%s".', $names));
    }
}
