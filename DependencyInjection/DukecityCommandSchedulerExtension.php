<?php

/** @noinspection PhpUnhandledExceptionInspection */

namespace Dukecity\CommandSchedulerBundle\DependencyInjection;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\EventSubscriber\ExecutionHistoryCleanupListener;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ProcessCommandRunner;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Process\Process;

/**
 * This is the class that loads and manages your bundle configuration
 * To learn more see {@link http://symfony.com/doc/current/cookbook/bundles/extension.html}.
 *
 * @see https://symfony.com/doc/current/bundles/configuration.html
 */
class DukecityCommandSchedulerExtension extends Extension
{
    /**
     * Set only if the bundle entity is used: its presence enables the bundle's Doctrine mapping
     * (DoctrineOrmMappingsPass $enabledParameter checks presence, not value).
     */
    public const string DEFAULT_ENTITY_MAPPING_PARAMETER = 'dukecity_command_scheduler.default_entity_mapping';

    /**
     * Set only if "execution_history" is enabled: its presence enables the mapping of the history entity.
     */
    public const string HISTORY_MAPPING_PARAMETER = 'dukecity_command_scheduler.execution_history_mapping';

    /**
     * {@inheritdoc}
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        // Default
        $config = $this->processConfiguration(new Configuration(), $configs);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.php');

        foreach ($config as $key => $value) {
            if (!is_array($value) && !is_scalar($value) && null !== $value) {
                throw new \InvalidArgumentException(sprintf('Unsupported value for dukecity_command_scheduler.%s.', $key));
            }

            $container->setParameter('dukecity_command_scheduler.'.$key, $value);
        }

        $entityClass = $config['scheduled_command_class'];
        if (!is_string($entityClass)) {
            throw new \InvalidArgumentException('dukecity_command_scheduler.scheduled_command_class must be a class name.');
        }

        // A custom entity extending BaseScheduledCommand must not get the bundle entity mapped as well
        // ("table already exists" in migrations): see DukecityCommandSchedulerBundle::build()
        $useDefaultEntity = ScheduledCommand::class === $entityClass;
        $container->setParameter('dukecity_command_scheduler.use_default_entity', $useDefaultEntity);

        if ($useDefaultEntity) {
            $container->setParameter(self::DEFAULT_ENTITY_MAPPING_PARAMETER, true);
        }

        // Configure ResolveTargetEntity to map interface to configured entity class
        $this->configureResolveTargetEntity($container, $entityClass);

        if (true === $config['process_isolation']) {
            $this->configureProcessIsolation($container);
        }

        $history = $config['execution_history'];
        if (is_array($history) && true === $history['enabled']) {
            $this->configureExecutionHistory($container, $history['keep']);
        }
    }

    /**
     * Option "execution_history": the services referenced with nullOnInvalid() exist, the entity is mapped.
     */
    private function configureExecutionHistory(ContainerBuilder $container, mixed $keep): void
    {
        $container->setParameter(self::HISTORY_MAPPING_PARAMETER, true);

        $container->register(ExecutionHistory::class, ExecutionHistory::class)
            ->setArguments([new Reference(ScheduledCommandStore::class), $keep]);

        $container->register(ExecutionHistoryCleanupListener::class, ExecutionHistoryCleanupListener::class)
            ->setArguments([new Reference(ExecutionHistory::class)])
            ->addTag('doctrine.event_listener', ['event' => 'preRemove']);
    }

    /**
     * Option "process_isolation": the executor runs every command through the ProcessCommandRunner (referenced with
     * nullOnInvalid()).
     */
    private function configureProcessIsolation(ContainerBuilder $container): void
    {
        if (!class_exists(Process::class)) {
            throw new \LogicException('The option "dukecity_command_scheduler.process_isolation" requires symfony/process: composer require symfony/process.');
        }

        $container->register(ProcessCommandRunner::class, ProcessCommandRunner::class)
            ->setArguments(['%dukecity_command_scheduler.console_path%', '%dukecity_command_scheduler.process_timeout%']);
    }

    /**
     * Configure Doctrine's ResolveTargetEntity listener to map the interface to the concrete entity class.
     */
    private function configureResolveTargetEntity(ContainerBuilder $container, string $entityClass): void
    {
        $resolveTargetEntities = [];
        if ($container->hasParameter('doctrine.orm.resolve_target_entities')) {
            $existing = $container->getParameter('doctrine.orm.resolve_target_entities');
            if (is_array($existing)) {
                $resolveTargetEntities = $existing;
            }
        }

        $resolveTargetEntities[ScheduledCommandInterface::class] = $entityClass;
        $container->setParameter('doctrine.orm.resolve_target_entities', $resolveTargetEntities);
    }

    /**
     * {@inheritdoc}
     */
    public function getAlias(): string
    {
        return 'dukecity_command_scheduler';
    }
}
