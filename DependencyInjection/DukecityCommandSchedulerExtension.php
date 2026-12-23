<?php

/** @noinspection PhpUnhandledExceptionInspection */

namespace Dukecity\CommandSchedulerBundle\DependencyInjection;

use Dukecity\CommandSchedulerBundle\Attribute\AsScheduledCommand;
use Dukecity\CommandSchedulerBundle\DependencyInjection\Compiler\ScheduledCommandDefinitionPass;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\EventSubscriber\ExecutionHistoryCleanupListener;
use Dukecity\CommandSchedulerBundle\EventSubscriber\FailureNotificationSubscriber;
use Dukecity\CommandSchedulerBundle\EventSubscriber\PingBackSubscriber;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackMessage;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackMessageHandler;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackSender;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\DueCommands;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ProcessCommandRunner;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\SymfonyScheduler\CommandSchedulerScheduleProvider;
use Dukecity\CommandSchedulerBundle\SymfonyScheduler\RunDueCommandsHandler;
use Dukecity\CommandSchedulerBundle\SymfonyScheduler\RunDueCommandsMessage;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * This is the class that loads and manages your bundle configuration
 * To learn more see {@link http://symfony.com/doc/current/cookbook/bundles/extension.html}.
 *
 * @see https://symfony.com/doc/current/bundles/configuration.html
 */
class DukecityCommandSchedulerExtension extends Extension implements PrependExtensionInterface
{
    public const string MIGRATIONS_NAMESPACE = 'Dukecity\\CommandSchedulerBundle\\Migrations\\Core';
    public const string HISTORY_MIGRATIONS_NAMESPACE = 'Dukecity\\CommandSchedulerBundle\\Migrations\\History';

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
        /** @var array<string, array<mixed>|scalar|null> $config the nodes of Configuration allow nothing else */
        $config = $this->processConfiguration(new Configuration(), $configs);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.php');

        foreach ($config as $key => $value) {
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

        // #[AsScheduledCommand] on autoconfigured console commands, collected by ScheduledCommandDefinitionPass
        $container->registerAttributeForAutoconfiguration(
            AsScheduledCommand::class,
            static function (ChildDefinition $definition, AsScheduledCommand $attribute): void {
                $definition->addTag(ScheduledCommandDefinitionPass::TAG, $attribute->toTagAttributes());
            }
        );

        // Configure ResolveTargetEntity to map interface to configured entity class
        $this->configureResolveTargetEntity($container, $entityClass);

        if (true === $config['register_migrations'] && !$container->hasExtension('doctrine_migrations')) {
            throw new \LogicException('The option "dukecity_command_scheduler.register_migrations" requires DoctrineMigrationsBundle: composer require doctrine/doctrine-migrations-bundle.');
        }

        if (true === $config['process_isolation']) {
            $this->configureProcessIsolation($container);
        }

        $history = $config['execution_history'];
        if (is_array($history) && true === $history['enabled']) {
            $this->configureExecutionHistory($container, $history['keep'], $history['output_length']);
        }

        if (true === $config['ping_back_async']) {
            $this->configurePingBackAsync($container);
        }

        $failureNotification = $config['failure_notification'];
        if (is_array($failureNotification) && true === $failureNotification['enabled']) {
            $this->configureFailureNotification($container, $failureNotification, $config['monitor_mail']);
        }

        $symfonyScheduler = $config['symfony_scheduler'];
        if (is_array($symfonyScheduler) && true === $symfonyScheduler['enabled'] && is_string($symfonyScheduler['name'])) {
            $this->configureSymfonyScheduler($container, $symfonyScheduler['name']);
        }
    }

    /**
     * Option "ping_back_async": PingBackSubscriber dispatches PingBackMessage on the default message bus.
     */
    private function configurePingBackAsync(ContainerBuilder $container): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            throw new \LogicException('The option "dukecity_command_scheduler.ping_back_async" requires symfony/messenger: composer require symfony/messenger.');
        }

        $container->getDefinition(PingBackSubscriber::class)->replaceArgument(3, new Reference('messenger.default_bus'));

        $container->register(PingBackMessageHandler::class, PingBackMessageHandler::class)
            ->setArguments([new Reference(PingBackSender::class)])
            ->addTag('messenger.message_handler', ['handles' => PingBackMessage::class]);
    }

    /**
     * Option "failure_notification": FailureNotificationSubscriber (the recipients default to "monitor_mail").
     *
     * @param array<mixed> $options
     */
    private function configureFailureNotification(ContainerBuilder $container, array $options, mixed $monitorMail): void
    {
        if (!interface_exists(NotifierInterface::class)) {
            throw new \LogicException('The option "dukecity_command_scheduler.failure_notification" requires symfony/notifier: composer require symfony/notifier.');
        }

        $container->register(FailureNotificationSubscriber::class, FailureNotificationSubscriber::class)
            ->setArguments([
                new Reference('logger'),
                new Reference('notifier', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                [] !== $options['recipients'] ? $options['recipients'] : $monitorMail,
                $options['channels'],
                $options['subject'],
            ])
            ->addTag('kernel.event_subscriber');
    }

    /**
     * Option "symfony_scheduler": the schedule "<name>" sends RunDueCommandsMessage every minute, its handler runs the
     * due commands.
     */
    private function configureSymfonyScheduler(ContainerBuilder $container, string $name): void
    {
        if (!interface_exists(ScheduleProviderInterface::class) || !interface_exists(MessageBusInterface::class)) {
            throw new \LogicException('The option "dukecity_command_scheduler.symfony_scheduler" requires symfony/scheduler and symfony/messenger: composer require symfony/scheduler symfony/messenger.');
        }

        $container->register(CommandSchedulerScheduleProvider::class, CommandSchedulerScheduleProvider::class)
            ->addTag('scheduler.schedule_provider', ['name' => $name]);

        $container->register(RunDueCommandsHandler::class, RunDueCommandsHandler::class)
            ->setArguments([
                new Reference(CommandSchedulerExecution::class),
                new Reference(DueCommands::class),
                '%kernel.environment%',
                new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag('messenger.message_handler', ['handles' => RunDueCommandsMessage::class]);
    }

    /**
     * Option "execution_history": the services referenced with nullOnInvalid() exist, the entity is mapped.
     */
    private function configureExecutionHistory(ContainerBuilder $container, mixed $keep, mixed $outputLength): void
    {
        $container->setParameter(self::HISTORY_MAPPING_PARAMETER, true);

        $container->register(ExecutionHistory::class, ExecutionHistory::class)
            ->setArguments([new Reference(ScheduledCommandStore::class), $keep, null, $outputLength]);

        $container->register(ExecutionHistoryCleanupListener::class, ExecutionHistoryCleanupListener::class)
            ->setArguments([new Reference(ExecutionHistory::class)])
            ->addTag('doctrine.event_listener', ['event' => 'preRemove']);
    }

    /**
     * Option "register_migrations": add the migration paths of the bundle to DoctrineMigrationsBundle, the one of the
     * history table only with "execution_history".
     *
     * Only these two options are read (the configuration is not processed yet: it may contain env placeholders).
     */
    public function prepend(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('doctrine_migrations')) {
            return;
        }

        $registerMigrations = false;
        $history = false;

        foreach ($container->getExtensionConfig($this->getAlias()) as $config) {
            if (!is_array($config)) {
                continue;
            }

            if (array_key_exists('register_migrations', $config)) {
                $registerMigrations = true === $config['register_migrations'];
            }

            if (array_key_exists('execution_history', $config)) {
                $value = $config['execution_history'];
                // canBeEnabled(): true, null or an array without "enabled" enable it
                $history = is_array($value) ? (bool) ($value['enabled'] ?? true) : (null === $value || true === $value);
            }
        }

        if (!$registerMigrations) {
            return;
        }

        $migrationsDir = dirname(__DIR__).'/Migrations';
        $paths = [self::MIGRATIONS_NAMESPACE => $migrationsDir.'/Core'];

        if ($history) {
            $paths[self::HISTORY_MIGRATIONS_NAMESPACE] = $migrationsDir.'/History';
        }

        $container->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => $paths]);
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
