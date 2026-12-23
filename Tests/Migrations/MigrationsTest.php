<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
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
use Dukecity\CommandSchedulerBundle\Migrations\Core\Version20261224000000;
use Dukecity\CommandSchedulerBundle\Migrations\Core\Version20261225000000;
use Dukecity\CommandSchedulerBundle\Migrations\History\Version20261222000001;
use Dukecity\CommandSchedulerBundle\Migrations\History\Version20261224000001;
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
    private static bool $databaseCreated = false;

    protected function setUp(): void
    {
        $this->connection = self::connect();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    /**
     * An empty database: in memory (SQLite), or "<dbname>_migrations" on the server of TEST_DATABASE_URL (MySQL,
     * PostgreSQL in CI). Not the database of the other tests: these tests drop and create the tables.
     */
    private static function connect(): Connection
    {
        $url = getenv('TEST_DATABASE_URL');
        if (false === $url || '' === $url || str_starts_with($url, 'sqlite')) {
            return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        }

        $params = new DsnParser(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql'])->parse($url);
        $database = ($params['dbname'] ?? 'scheduler_test').'_migrations';
        $isPostgres = 'pdo_pgsql' === ($params['driver'] ?? null);

        // connected to the server (PostgreSQL: to its default database) to create the test database
        $serverParams = $params;
        unset($serverParams['dbname']);
        if ($isPostgres) {
            $serverParams['dbname'] = 'postgres';
        }
        if (!self::$databaseCreated) {
            $server = DriverManager::getConnection($serverParams);
            try {
                $server->createSchemaManager()->createDatabase($database);
            } catch (DBALException) {
                // it exists (from an earlier run)
            } finally {
                $server->close();
            }
            self::$databaseCreated = true;
        }

        $connection = DriverManager::getConnection(['dbname' => $database] + $params);
        $schemaManager = $connection->createSchemaManager();
        foreach (['scheduled_command_execution', 'scheduled_command', 'doctrine_migration_versions'] as $table) {
            if ($schemaManager->tablesExist([$table])) {
                $schemaManager->dropTable($table);
            }
        }

        return $connection;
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

    /**
     * @param non-empty-string $nameIndex
     */
    private function createTableOfAnOlderVersion(string $nameIndex): void
    {
        // the table of bundle version 5/6 (no version, notes, tags, ...)
        $this->createTable(
            [
                Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(150)->create(),
                Column::editor()->setUnquotedName('command')->setTypeName(Types::STRING)->setLength(200)->create(),
                Column::editor()->setUnquotedName('arguments')->setTypeName(Types::TEXT)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('cron_expression')->setTypeName(Types::STRING)->setLength(200)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('last_execution')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('last_return_code')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('log_file')->setTypeName(Types::STRING)->setLength(150)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('priority')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('execute_immediately')->setTypeName(Types::BOOLEAN)->create(),
                Column::editor()->setUnquotedName('disabled')->setTypeName(Types::BOOLEAN)->create(),
                Column::editor()->setUnquotedName('locked')->setTypeName(Types::BOOLEAN)->create(),
            ],
            $nameIndex,
        );
        $this->connection->insert('scheduled_command', [
            'name' => 'old', 'command' => 'cache:clear', 'cron_expression' => '@daily', 'priority' => 0,
            'execute_immediately' => false, 'disabled' => false, 'locked' => false,
        ], ['execute_immediately' => Types::BOOLEAN, 'disabled' => Types::BOOLEAN, 'locked' => Types::BOOLEAN]);
    }

    /**
     * Create the table "scheduled_command" in the SQL of the platform.
     *
     * @param non-empty-list<Column> $columns
     * @param non-empty-string|null  $uniqueNameIndex a unique index on "name"
     */
    private function createTable(array $columns, ?string $uniqueNameIndex = null): void
    {
        $editor = Table::editor()
            ->setUnquotedName('scheduled_command')
            ->setColumns(...$columns)
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());

        if (null !== $uniqueNameIndex) {
            $editor->addIndex(Index::editor()->setUnquotedName($uniqueNameIndex)->setType(IndexType::UNIQUE)->setUnquotedColumnNames('name')->create());
        }

        $this->connection->createSchemaManager()->createTable($editor->create());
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
        $this->createTable([
            Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
            Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(150)->create(),
            Column::editor()->setUnquotedName('command')->setTypeName(Types::STRING)->setLength(200)->create(),
            // quoted: PostgreSQL folds unquoted names to lower case
            Column::editor()->setQuotedName('cronExpression')->setTypeName(Types::STRING)->setLength(200)->setNotNull(false)->create(),
        ]);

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
        $this->connection->insert(
            'scheduled_command',
            // notes: MySQL has no default values for TEXT columns (the entity always sets it)
            ['name' => 'kept', 'command' => 'about', 'priority' => 0, 'execute_immediately' => false, 'disabled' => false, 'locked' => false, 'version' => 1, 'notes' => ''],
            ['execute_immediately' => Types::BOOLEAN, 'disabled' => Types::BOOLEAN, 'locked' => Types::BOOLEAN],
        );

        $tester = new CommandTester(new ExecuteCommand($this->dependencyFactory(true)));
        $tester->execute(['versions' => [Version20261223000000::class], '--down' => true], ['interactive' => false]);

        $columns = array_map(static fn ($column) => $column->getObjectName()->toString(), $this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName('scheduled_command'));
        $this->assertNotContains('timeout', $columns);
        $this->assertNotContains('catch_up', $columns);
        $this->assertSame('kept', $this->connection->fetchOne('SELECT name FROM scheduled_command'));
    }

    public function testRetryMigrationCanBeReverted(): void
    {
        $this->migrate();

        $tester = new CommandTester(new ExecuteCommand($this->dependencyFactory(true)));
        $tester->execute(['versions' => [Version20261225000000::class], '--down' => true], ['interactive' => false]);

        $table = $this->connection->createSchemaManager()->introspectTableByUnquotedName('scheduled_command');
        foreach (['retries', 'retry_delay', 'retry_count', 'retry_at'] as $column) {
            $this->assertFalse($table->hasColumn($column), $column);
        }
        $this->assertTrue($table->hasColumn('defined_in_code'));
    }

    public function testDefinedInCodeMigrationCanBeReverted(): void
    {
        $this->migrate();

        $tester = new CommandTester(new ExecuteCommand($this->dependencyFactory(true)));
        $tester->execute(['versions' => [Version20261224000000::class], '--down' => true], ['interactive' => false]);

        $this->assertFalse($this->connection->createSchemaManager()->introspectTableByUnquotedName('scheduled_command')->hasColumn('defined_in_code'));
        $this->assertTrue($this->connection->createSchemaManager()->introspectTableByUnquotedName('scheduled_command')->hasColumn('catch_up'));
    }

    public function testHistoryOutputMigrationCanBeReverted(): void
    {
        $this->migrate();

        $tester = new CommandTester(new ExecuteCommand($this->dependencyFactory(true)));
        $tester->execute(['versions' => [Version20261224000001::class], '--down' => true], ['interactive' => false]);

        $table = $this->connection->createSchemaManager()->introspectTableByUnquotedName('scheduled_command_execution');
        $this->assertFalse($table->hasColumn('output'));
        $this->assertTrue($table->hasColumn('hostname'));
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
        $this->connection->createSchemaManager()->dropIndex('to_be_removed', 'scheduled_command');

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
