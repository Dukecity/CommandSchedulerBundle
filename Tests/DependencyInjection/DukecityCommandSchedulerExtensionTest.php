<?php

namespace App\Tests\DependencyInjection;

use Dukecity\CommandSchedulerBundle\DependencyInjection\DukecityCommandSchedulerExtension;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\EventSubscriber\ExecutionHistoryCleanupListener;
use Dukecity\CommandSchedulerBundle\EventSubscriber\FailureNotificationSubscriber;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ProcessCommandRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\Yaml\Yaml;

class DukecityCommandSchedulerExtensionTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $config
     * @param array<string, array<string, mixed>> $expected
     */
    #[DataProvider('provideConfiguration')]
    public function testConfiguration(string $rootNode, array $config, array $expected): void
    {
        $builder = new ContainerBuilder();

        $ext = new DukecityCommandSchedulerExtension();

        $ext->load($config, $builder);

        foreach ($expected[$rootNode] as $key => $value) {
            $this->assertEquals($value, $builder->getParameter($rootNode.'.'.(string) $key));
        }
    }

    /**
     * Check if config files are correct.
     *
     * @return list<array{string, array<string, array<string, mixed>>, array<string, array<string, mixed>>}>
     */
    public static function provideConfiguration(): array
    {
        $rootNode = 'dukecity_command_scheduler';

        $dir = __DIR__.'/configuration_set/';

        $configFiles = glob($dir.'config_*.yml') ?: [];
        $resultFiles = glob($dir.'result_*.yml') ?: [];

        sort($configFiles);
        sort($resultFiles);

        $tests = [];

        foreach ($configFiles as $k => $file) {
            /** @var array<string, array<string, mixed>> $config */
            $config = Yaml::parseFile($file);
            /** @var array<string, array<string, mixed>> $expected */
            $expected = Yaml::parseFile($resultFiles[$k]);
            $tests[] = [$rootNode, $config, $expected];
        }

        return $tests;
    }

    /**
     * Secure by default: without an access_control rule the GUI must not be open to everybody.
     */
    public function testAccessRoleDefaultsToAdmin(): void
    {
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([[]], $builder);
        $this->assertSame('ROLE_ADMIN', $builder->getParameter('dukecity_command_scheduler.access_role'));

        // explicit opt-out
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([['access_role' => null]], $builder);
        $this->assertNull($builder->getParameter('dukecity_command_scheduler.access_role'));
    }

    public function testExecutionHistoryIsDisabledByDefault(): void
    {
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([[]], $builder);

        $this->assertSame(['enabled' => false, 'keep' => 100, 'output_length' => 4000], $builder->getParameter('dukecity_command_scheduler.execution_history'));
        $this->assertFalse($builder->hasDefinition(ExecutionHistory::class));
        $this->assertFalse($builder->hasDefinition(ExecutionHistoryCleanupListener::class));
        // the presence of the parameter enables the mapping of the history entity
        $this->assertFalse($builder->hasParameter(DukecityCommandSchedulerExtension::HISTORY_MAPPING_PARAMETER));
    }

    public function testExecutionHistoryCanBeEnabled(): void
    {
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([['execution_history' => ['keep' => 10, 'output_length' => 0]]], $builder);

        $this->assertTrue($builder->hasParameter(DukecityCommandSchedulerExtension::HISTORY_MAPPING_PARAMETER));
        $this->assertSame(10, $builder->getDefinition(ExecutionHistory::class)->getArgument(1));
        $this->assertSame(0, $builder->getDefinition(ExecutionHistory::class)->getArgument(3));
        $this->assertSame(
            [['event' => 'preRemove']],
            $builder->getDefinition(ExecutionHistoryCleanupListener::class)->getTag('doctrine.event_listener')
        );
    }

    public function testFailureNotification(): void
    {
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([[]], $builder);
        $this->assertFalse($builder->hasDefinition(FailureNotificationSubscriber::class));

        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([['monitor_mail' => ['monitor@example.com'], 'failure_notification' => true]], $builder);
        $definition = $builder->getDefinition(FailureNotificationSubscriber::class);
        $this->assertSame([['monitor@example.com'], ['email'], 'Scheduled command "{name}" failed on {host}'], array_slice($definition->getArguments(), 2));
        $this->assertTrue($definition->hasTag('kernel.event_subscriber'));

        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([['monitor_mail' => ['monitor@example.com'], 'failure_notification' => ['recipients' => ['ops@example.com'], 'channels' => []]]], $builder);
        $this->assertSame([['ops@example.com'], []], array_slice($builder->getDefinition(FailureNotificationSubscriber::class)->getArguments(), 2, 2));
    }

    public function testExecutionHistoryKeepMustBePositive(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new DukecityCommandSchedulerExtension()->load([['execution_history' => ['keep' => 0]]], new ContainerBuilder());
    }

    /**
     * @param list<array<string, mixed>> $configs
     *
     * @return list<array<mixed>> the prepended doctrine_migrations configuration
     */
    private static function prependMigrations(array $configs, bool $migrationsBundle = true): array
    {
        $builder = new ContainerBuilder();
        if ($migrationsBundle) {
            $builder->registerExtension(new class extends Extension {
                public function load(array $configs, ContainerBuilder $container): void
                {
                }

                public function getAlias(): string
                {
                    return 'doctrine_migrations';
                }
            });
        }

        $extension = new DukecityCommandSchedulerExtension();
        $builder->registerExtension($extension);
        foreach ($configs as $config) {
            $builder->loadFromExtension($extension->getAlias(), $config);
        }
        $extension->prepend($builder);

        return $migrationsBundle ? array_map(self::toArray(...), $builder->getExtensionConfig('doctrine_migrations')) : [];
    }

    public function testMigrationsAreNotRegisteredByDefault(): void
    {
        $this->assertSame([], self::prependMigrations([['execution_history' => true]]));
    }

    public function testMigrationsAreRegistered(): void
    {
        $paths = self::toArray(self::prependMigrations([['register_migrations' => true]])[0]['migrations_paths']);

        $this->assertSame([DukecityCommandSchedulerExtension::MIGRATIONS_NAMESPACE], array_keys($paths));
        $this->assertDirectoryExists($paths[DukecityCommandSchedulerExtension::MIGRATIONS_NAMESPACE]);
    }

    /**
     * @param array<string, mixed> $historyConfig
     */
    #[DataProvider('provideHistoryConfig')]
    public function testHistoryMigrationsOnlyWithExecutionHistory(mixed $historyConfig, bool $expected): void
    {
        $paths = self::toArray(self::prependMigrations([['register_migrations' => true], ['execution_history' => $historyConfig]])[0]['migrations_paths']);

        $this->assertSame($expected, isset($paths[DukecityCommandSchedulerExtension::HISTORY_MIGRATIONS_NAMESPACE]));
        if ($expected) {
            $this->assertDirectoryExists($paths[DukecityCommandSchedulerExtension::HISTORY_MIGRATIONS_NAMESPACE]);
        }
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function provideHistoryConfig(): iterable
    {
        yield 'true' => [true, true];
        yield 'null' => [null, true];
        yield 'keep only' => [['keep' => 5], true];
        yield 'enabled' => [['enabled' => true], true];
        yield 'false' => [false, false];
        yield 'disabled' => [['enabled' => false], false];
    }

    public function testRegisterMigrationsRequiresTheMigrationsBundle(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('doctrine/doctrine-migrations-bundle');

        new DukecityCommandSchedulerExtension()->load([['register_migrations' => true]], new ContainerBuilder());
    }

    public function testPrependWithoutTheMigrationsBundleDoesNothing(): void
    {
        $this->assertSame([], self::prependMigrations([['register_migrations' => true]], false));
    }

    public function testScheduledCommandClassDefaultValue(): void
    {
        $builder = new ContainerBuilder();
        $ext = new DukecityCommandSchedulerExtension();

        // Load with minimal config (no scheduled_command_class specified)
        $ext->load([['doctrine_manager' => 'default']], $builder);

        $this->assertTrue($builder->hasParameter('dukecity_command_scheduler.scheduled_command_class'));
        $this->assertSame(
            ScheduledCommand::class,
            $builder->getParameter('dukecity_command_scheduler.scheduled_command_class')
        );
    }

    public function testScheduledCommandClassCustomValue(): void
    {
        $builder = new ContainerBuilder();
        $ext = new DukecityCommandSchedulerExtension();

        $customClass = 'App\Entity\MyCustomScheduledCommand';
        $ext->load([['scheduled_command_class' => $customClass, 'doctrine_manager' => 'default']], $builder);

        $this->assertSame(
            $customClass,
            $builder->getParameter('dukecity_command_scheduler.scheduled_command_class')
        );
    }

    public function testResolveTargetEntityConfigured(): void
    {
        $builder = new ContainerBuilder();
        $ext = new DukecityCommandSchedulerExtension();

        $ext->load([['doctrine_manager' => 'default']], $builder);

        $this->assertTrue($builder->hasParameter('doctrine.orm.resolve_target_entities'));

        $resolveTargetEntities = $builder->getParameter('doctrine.orm.resolve_target_entities');
        $this->assertIsArray($resolveTargetEntities);
        $this->assertArrayHasKey(ScheduledCommandInterface::class, $resolveTargetEntities);
        $this->assertSame(
            ScheduledCommand::class,
            $resolveTargetEntities[ScheduledCommandInterface::class]
        );
    }

    public function testResolveTargetEntityWithCustomClass(): void
    {
        $builder = new ContainerBuilder();
        $ext = new DukecityCommandSchedulerExtension();

        $customClass = 'App\Entity\CustomCommand';
        $ext->load([['scheduled_command_class' => $customClass, 'doctrine_manager' => 'default']], $builder);

        $resolveTargetEntities = $builder->getParameter('doctrine.orm.resolve_target_entities');
        $this->assertIsArray($resolveTargetEntities);
        $this->assertSame(
            $customClass,
            $resolveTargetEntities[ScheduledCommandInterface::class]
        );
    }

    public function testUseDefaultEntityParameterTrueWhenDefaultClass(): void
    {
        $builder = new ContainerBuilder();
        $ext = new DukecityCommandSchedulerExtension();

        // Load with default entity class (or no class specified)
        $ext->load([['doctrine_manager' => 'default']], $builder);

        $this->assertTrue($builder->hasParameter('dukecity_command_scheduler.use_default_entity'));
        $this->assertTrue($builder->getParameter('dukecity_command_scheduler.use_default_entity'));
        $this->assertTrue($builder->hasParameter(DukecityCommandSchedulerExtension::DEFAULT_ENTITY_MAPPING_PARAMETER));
    }

    public function testUseDefaultEntityParameterFalseWhenCustomClass(): void
    {
        $builder = new ContainerBuilder();
        $ext = new DukecityCommandSchedulerExtension();

        $customClass = 'App\Entity\CustomScheduledCommand';
        $ext->load([['scheduled_command_class' => $customClass, 'doctrine_manager' => 'default']], $builder);

        $this->assertTrue($builder->hasParameter('dukecity_command_scheduler.use_default_entity'));
        $this->assertFalse($builder->getParameter('dukecity_command_scheduler.use_default_entity'));
        // its presence would enable the bundle entity mapping (DoctrineOrmMappingsPass $enabledParameter)
        $this->assertFalse($builder->hasParameter(DukecityCommandSchedulerExtension::DEFAULT_ENTITY_MAPPING_PARAMETER));
    }

    /**
     * @return iterable<string, array{mixed, int|false}>
     */
    public static function lockTimeoutProvider(): iterable
    {
        yield 'default' => [null, false];
        yield 'false' => [false, false];
        yield 'zero' => [0, false];
        yield 'int' => [300, 300];
        yield 'numeric string (env var)' => ['600', 600];
    }

    /**
     * "lock_timeout" is either false (disabled) or a positive int: false must never reach an int parameter
     * and silently become a timeout of 0 seconds.
     */
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function logPathProvider(): iterable
    {
        yield 'false' => [false, ''];
        yield 'null' => [null, ''];
        yield 'empty' => ['', ''];
        yield 'directory' => ['/var/log/scheduler', '/var/log/scheduler'];
    }

    /**
     * false / null disable the log files: they must not reach the string argument of the executor.
     */
    #[DataProvider('logPathProvider')]
    public function testLogPathIsNormalized(mixed $value, string $expected): void
    {
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([['log_path' => $value]], $builder);

        $this->assertSame($expected, $builder->getParameter('dukecity_command_scheduler.log_path'));
    }

    public function testInvalidLogPathIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new DukecityCommandSchedulerExtension()->load([['log_path' => 42]], new ContainerBuilder());
    }

    #[DataProvider('lockTimeoutProvider')]
    public function testLockTimeoutIsNormalized(mixed $value, int|false $expected): void
    {
        $builder = new ContainerBuilder();
        $config = ['doctrine_manager' => 'default'];
        if (null !== $value) {
            $config['lock_timeout'] = $value;
        }

        (new DukecityCommandSchedulerExtension())->load([$config], $builder);

        $this->assertSame($expected, $builder->getParameter('dukecity_command_scheduler.lock_timeout'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidLockTimeoutProvider(): iterable
    {
        yield 'negative' => [-1];
        yield 'true' => [true];
        yield 'text' => ['one hour'];
    }

    #[DataProvider('invalidLockTimeoutProvider')]
    public function testInvalidLockTimeoutIsRejected(mixed $value): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new DukecityCommandSchedulerExtension())->load([['lock_timeout' => $value]], new ContainerBuilder());
    }

    /**
     * @return array<mixed>
     */
    private static function toArray(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    public function testNullListsAreEmpty(): void
    {
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([['excluded_commands' => null]], $builder);

        $this->assertSame([], $builder->getParameter('dukecity_command_scheduler.excluded_commands'));
    }

    public function testSingleDangerousCommandsCanBeAllowed(): void
    {
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([['allowed_dangerous_commands' => 'assets:install, scheduler:sync']], $builder);

        $policy = $builder->getParameterBag()->resolveValue($builder->getDefinition(CommandPolicy::class)->getArguments());
        $this->assertIsArray($policy);
        $this->assertFalse($policy[3], 'allow_dangerous_commands');
        $this->assertSame(['assets:install', 'scheduler:sync'], $policy[5]);
    }

    public function testInvalidContentSecurityPolicyIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"content_security_policy" must be a policy or null');

        new DukecityCommandSchedulerExtension()->load([['content_security_policy' => ' ']], new ContainerBuilder());
    }

    public function testScheduledCommandClassMustBeAString(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('scheduled_command_class must be a class name');

        new DukecityCommandSchedulerExtension()->load([['scheduled_command_class' => 42]], new ContainerBuilder());
    }

    public function testProcessIsolationRegistersTheProcessRunner(): void
    {
        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([['process_isolation' => true]], $builder);

        $this->assertSame(
            ['%dukecity_command_scheduler.console_path%', '%dukecity_command_scheduler.process_timeout%'],
            $builder->getDefinition(ProcessCommandRunner::class)->getArguments()
        );
    }

    public function testOtherResolvedTargetEntitiesAreKept(): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('doctrine.orm.resolve_target_entities', ['App\UserInterface' => 'App\User']);
        new DukecityCommandSchedulerExtension()->load([], $builder);

        $this->assertSame(
            ['App\UserInterface' => 'App\User', ScheduledCommandInterface::class => ScheduledCommand::class],
            $builder->getParameter('doctrine.orm.resolve_target_entities')
        );
    }

    /**
     * An extension config can hold any value: the configuration tree refuses it later, with a better message.
     */
    public function testPrependIgnoresAConfigThatIsNoArray(): void
    {
        $builder = new ContainerBuilder();
        $migrations = $this->createStub(ExtensionInterface::class);
        $migrations->method('getAlias')->willReturn('doctrine_migrations');
        $builder->registerExtension($migrations);
        $extension = new DukecityCommandSchedulerExtension();
        $builder->setExtensionConfig($extension->getAlias(), [true, ['register_migrations' => true]]);

        $extension->prepend($builder);

        $this->assertCount(1, $builder->getExtensionConfig('doctrine_migrations'));
    }
}
