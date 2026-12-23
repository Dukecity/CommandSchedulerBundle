<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Doctrine\Migrations\Tools\Console\Command\ExecuteCommand;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Dukecity\CommandSchedulerBundle\DependencyInjection\DukecityCommandSchedulerExtension;
use Dukecity\CommandSchedulerBundle\Entity\History\ScheduledCommandExecution;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Migrations\Core\Version20261222000000;
use Dukecity\CommandSchedulerBundle\Migrations\Core\Version20261223000000;
use Dukecity\CommandSchedulerBundle\Migrations\History\Version20261222000001;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The migrations must create exactly the schema of the entity mapping (with the "underscore" naming strategy of
 * Symfony applications): doctrine:migrations:diff finds nothing afterwards.
 */
class MigrationsTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    /**
     * @param bool $history also the migrations of "execution_history"
     */
    private function migrate(bool $history = true, int $expectedExitCode = Command::SUCCESS): string
    {
        $tester = new CommandTester(new MigrateCommand($this->dependencyFactory($history)));
        $exitCode = $tester->execute([], ['interactive' => false]);

        $this->assertSame($expectedExitCode, $exitCode, $tester->getDisplay());

        return $tester->getDisplay();
    }

    private function dependencyFactory(bool $history): DependencyFactory
    {
        $paths = [DukecityCommandSchedulerExtension::MIGRATIONS_NAMESPACE => self::ROOT.'Migrations/Core'];
        if ($history) {
            $paths[DukecityCommandSchedulerExtension::HISTORY_MIGRATIONS_NAMESPACE] = self::ROOT.'Migrations/History';
        }

        return DependencyFactory::fromConnection(
            new ConfigurationArray(['migrations_paths' => $paths]),
            new ExistingConnection($this->connection)
        );
    }

    /**
     * SQL that doctrine:schema:update would still execute for the mapped entities.
     *
     * @param list<class-string> $entities
     *
     * @return list<string>
     */
    private function schemaDifference(array $entities = [ScheduledCommand::class, ScheduledCommandExecution::class]): array
    {
        $config = ORMSetup::createAttributeMetadataConfig([self::ROOT.'Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
        $config->enableNativeLazyObjects(true);
        $config->setUseSchemaEditorApi(true);
        $em = new EntityManager($this->connection, $config);

        // the table of doctrine/migrations is not part of the entity mapping
        $configuration = $this->connection->getConfiguration();
        $configuration->setSchemaAssetsFilter(
            static fn (string|AbstractAsset $asset): bool => 'doctrine_migration_versions' !== ($asset instanceof AbstractAsset ? $asset->getName() : $asset)
        );

        try {
            return new SchemaTool($em)->getUpdateSchemaSql(
                array_map(static fn (string $class) => $em->getClassMetadata($class), $entities)
            );
        } finally {
            $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        }
    }

    public function testFreshDatabase(): void
    {
        $this->migrate();

        $this->assertSame([], $this->schemaDifference());
    }

    public function testHistoryTableOnlyWithItsMigrations(): void
    {
        $this->migrate(history: false);

        $this->assertSame([], $this->schemaDifference([ScheduledCommand::class]));
        $this->assertFalse($this->connection->createSchemaManager()->tablesExist(['scheduled_command_execution']));
    }

    /**
     * Tables created by doctrine:schema:update (or doctrine:migrations:diff): nothing to do.
     */
    public function testSchemaCreatedFromTheMapping(): void
    {
        foreach ($this->schemaDifference() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->migrate();

        $this->assertSame([], $this->schemaDifference());
    }

    private function createTableOfAnOlderVersion(string $nameIndex): void
    {
        $this->connection->executeStatement(<<<'SQL'
            CREATE TABLE scheduled_command (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                name VARCHAR(150) NOT NULL,
                command VARCHAR(200) NOT NULL,
                arguments CLOB DEFAULT NULL,
                cron_expression VARCHAR(200) DEFAULT NULL,
                last_execution DATETIME DEFAULT NULL,
                last_return_code INTEGER DEFAULT NULL,
                log_file VARCHAR(150) DEFAULT NULL,
                priority INTEGER NOT NULL,
                execute_immediately BOOLEAN NOT NULL,
                disabled BOOLEAN NOT NULL,
                locked BOOLEAN NOT NULL
            )
            SQL);
        $this->connection->executeStatement(sprintf('CREATE UNIQUE INDEX %s ON scheduled_command (name)', $nameIndex));
        $this->connection->insert('scheduled_command', [
            'name' => 'old', 'command' => 'cache:clear', 'cron_expression' => '@daily', 'priority' => 0,
            'execute_immediately' => 0, 'disabled' => 0, 'locked' => 0,
        ]);
    }

    /**
     * A table of an older version: the missing columns are added, the rows kept.
     */
    public function testExistingTableOfAnOlderVersionIsCompleted(): void
    {
        $this->createTableOfAnOlderVersion('UNIQ_EA0DBC905E237E06');

        $this->migrate();

        $row = $this->connection->fetchAssociative('SELECT name, version, notes, tags, timeout, catch_up FROM scheduled_command');
        $this->assertEquals(['name' => 'old', 'version' => 1, 'notes' => '', 'tags' => null, 'timeout' => null, 'catch_up' => 1], $row);
        $this->assertSame([], $this->schemaDifference());
    }

    /**
     * A unique index on "name" under another name is kept, no second one is added.
     */
    public function testExistingIndexUnderAnotherNameIsKept(): void
    {
        $this->createTableOfAnOlderVersion('my_name_index');

        $this->migrate();

        $indexes = array_map(
            static fn ($index): string => $index->getObjectName()->getIdentifier()->getValue(),
            $this->connection->createSchemaManager()->introspectTableIndexesByUnquotedName('scheduled_command')
        );
        $this->assertContains('my_name_index', $indexes);
        $this->assertNotContains('UNIQ_EA0DBC905E237E06', $indexes);
    }

    public function testTableOfAnotherNamingStrategyIsRefused(): void
    {
        $this->connection->executeStatement('CREATE TABLE scheduled_command (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(150) NOT NULL, command VARCHAR(200) NOT NULL, cronExpression VARCHAR(200) DEFAULT NULL)');

        try {
            $this->migrate();
            $this->fail('The migration must be aborted.');
        } catch (AbortMigration $e) {
            $this->assertStringContainsString('"cronExpression" instead of "cron_expression"', $e->getMessage());
        }

        $this->assertFalse($this->connection->createSchemaManager()->introspectTableByUnquotedName('scheduled_command')->hasColumn('cron_expression'));
    }

    /**
     * Reverting the columns "timeout" and "catch_up" keeps the table and its rows.
     */
    public function testTimeoutMigrationCanBeReverted(): void
    {
        $this->migrate();
        $this->connection->insert('scheduled_command', ['name' => 'kept', 'command' => 'about', 'priority' => 0, 'execute_immediately' => 0, 'disabled' => 0, 'locked' => 0, 'version' => 1]);

        $tester = new CommandTester(new ExecuteCommand($this->dependencyFactory(true)));
        $tester->execute(['versions' => [Version20261223000000::class], '--down' => true], ['interactive' => false]);

        $columns = array_map(static fn ($column) => $column->getObjectName()->toString(), $this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName('scheduled_command'));
        $this->assertNotContains('timeout', $columns);
        $this->assertNotContains('catch_up', $columns);
        $this->assertSame('kept', $this->connection->fetchOne('SELECT name FROM scheduled_command'));
    }

    public function testHistoryMigrationCanBeReverted(): void
    {
        $this->migrate();

        $tester = new CommandTester(new ExecuteCommand($this->dependencyFactory(true)));
        $tester->execute(['versions' => [Version20261222000001::class], '--down' => true], ['interactive' => false]);

        $this->assertFalse($this->connection->createSchemaManager()->tablesExist(['scheduled_command_execution']));
        $this->assertTrue($this->connection->createSchemaManager()->tablesExist(['scheduled_command']));
    }

    /**
     * An old table without the unique index on "name": it is added.
     */
    public function testMissingIndexIsAdded(): void
    {
        $this->createTableOfAnOlderVersion('to_be_removed');
        $this->connection->executeStatement('DROP INDEX to_be_removed');

        $this->migrate();

        $this->assertSame([], $this->schemaDifference());
    }

    public function testTimeoutMigrationCanBeRevertedWithoutTheTable(): void
    {
        $this->migrate();
        $this->connection->executeStatement('DROP TABLE scheduled_command');

        $tester = new CommandTester(new ExecuteCommand($this->dependencyFactory(true)));
        $exitCode = $tester->execute(['versions' => [Version20261223000000::class], '--down' => true], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
    }

    /**
     * The table may be older than the migrations: reverting the baseline never drops it.
     */
    public function testBaselineCannotBeReverted(): void
    {
        $this->migrate();
        $tester = new CommandTester(new ExecuteCommand($this->dependencyFactory(true)));

        try {
            $tester->execute(['versions' => [Version20261222000000::class], '--down' => true], ['interactive' => false]);
            $this->fail('The baseline must be irreversible.');
        } catch (IrreversibleMigration $e) {
            $this->assertStringContainsString('drop it manually', $e->getMessage());
        }

        $this->assertTrue($this->connection->createSchemaManager()->tablesExist(['scheduled_command']));
    }
}
