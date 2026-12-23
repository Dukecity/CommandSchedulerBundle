<?php

namespace Dukecity\CommandSchedulerBundle;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Dukecity\CommandSchedulerBundle\DependencyInjection\Compiler\ScheduledCommandDefinitionPass;
use Dukecity\CommandSchedulerBundle\DependencyInjection\DukecityCommandSchedulerExtension;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpKernel\Bundle\Bundle;

class DukecityCommandSchedulerBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // before AddConsoleCommandPass: reads the "console.command" tags of the commands with #[AsScheduledCommand]
        $container->addCompilerPass(new ScheduledCommandDefinitionPass(), PassConfig::TYPE_BEFORE_REMOVING, 10);

        $ormCompilerClass = DoctrineOrmMappingsPass::class;

        if (class_exists($ormCompilerClass)) {
            $namespaces = ['Dukecity\CommandSchedulerBundle\Entity'];
            $directories = [realpath(__DIR__.'/Entity')];
            // register the mapping for the entity manager configured with "doctrine_manager"
            // (DoctrineOrmMappingsPass falls back to doctrine.default_entity_manager)
            $managerParameters = ['dukecity_command_scheduler.doctrine_manager'];
            // only map the bundle entity if no custom "scheduled_command_class" is configured
            // (the parameter is set by the extension in that case only, its presence enables the mapping)
            $enabledParameter = DukecityCommandSchedulerExtension::DEFAULT_ENTITY_MAPPING_PARAMETER;

            $driver = new Definition(AttributeDriver::class, [$directories]);
            // the history entity has its own mapping, enabled with "execution_history" (for every entity class)
            $driver->addMethodCall('addExcludePaths', [[realpath(__DIR__.'/Entity/History')]]);

            $container->addCompilerPass(
                new DoctrineOrmMappingsPass(
                    $driver,
                    $namespaces,
                    $managerParameters,
                    $enabledParameter
                )
            );

            $container->addCompilerPass(
                new DoctrineOrmMappingsPass(
                    new Definition(AttributeDriver::class, [[realpath(__DIR__.'/Entity/History')]]),
                    ['Dukecity\CommandSchedulerBundle\Entity\History'],
                    $managerParameters,
                    DukecityCommandSchedulerExtension::HISTORY_MAPPING_PARAMETER
                )
            );
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getContainerExtension(): DukecityCommandSchedulerExtension
    {
        $class = $this->getContainerExtensionClass();

        return new $class();
    }

    /**
     * {@inheritdoc}
     */
    protected function getContainerExtensionClass(): string
    {
        return DukecityCommandSchedulerExtension::class;
    }
}
