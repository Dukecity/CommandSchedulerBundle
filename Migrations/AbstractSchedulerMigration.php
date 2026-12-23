<?php

namespace Dukecity\CommandSchedulerBundle\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates a table of the bundle, or adds the columns and indexes missing in an existing one (a table created by an
 * older version of the bundle, or with doctrine:schema:update). Existing columns are never changed or dropped.
 *
 * The column names are those of the "underscore" naming strategy (the default of Symfony applications).
 *
 * @internal
 */
abstract class AbstractSchedulerMigration extends AbstractMigration
{
    /**
     * MySQL commits implicitly after every DDL statement (CREATE / ALTER TABLE): a transaction around them would be
     * committed already when Doctrine Migrations commits it (deprecated by doctrine/migrations). PostgreSQL and SQLite
     * run DDL in transactions: a failing migration leaves no half-changed table.
     */
    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    protected function createOrCompleteTable(Schema $schema, Table $target): void
    {
        $tableName = $target->getObjectName()->toString();

        if (!$schema->hasTable($tableName)) {
            foreach ($this->platform->getCreateTableSQL($target) as $sql) {
                $this->addSql($sql);
            }

            return;
        }

        $current = $schema->getTable($tableName);
        $editor = $current->edit();

        foreach ($target->getColumns() as $column) {
            $columnName = $column->getObjectName()->getIdentifier()->getValue();

            if ($current->hasColumn($columnName)) {
                continue;
            }

            // e.g. "cronExpression" instead of "cron_expression": never add a second column for the same field
            $camelCase = lcfirst(str_replace('_', '', ucwords($columnName, '_')));
            $this->abortIf(
                $camelCase !== $columnName && $current->hasColumn($camelCase),
                sprintf('The table %s has the column "%s" instead of "%s": it was created with another Doctrine naming strategy than "underscore", these migrations do not fit it. Use doctrine:migrations:diff instead.', $tableName, $camelCase, $columnName)
            );

            $editor->addColumn($column);
        }

        foreach ($target->getIndexes() as $index) {
            if (!$this->hasIndexOn($current, $index)) {
                $editor->addIndex($index);
            }
        }

        $diff = $this->sm->createComparator(new ComparatorConfig()->withReportModifiedIndexes(false))->compareTables($current, $editor->create());

        foreach ($this->platform->getAlterTableSQL($diff) as $sql) {
            $this->addSql($sql);
        }
    }

    /**
     * @param non-empty-string ...$columnNames
     */
    protected function dropColumnsIfExist(Schema $schema, string $tableName, string ...$columnNames): void
    {
        if (!$schema->hasTable($tableName)) {
            return;
        }

        $current = $schema->getTable($tableName);
        $editor = $current->edit();

        foreach ($columnNames as $columnName) {
            if ($current->hasColumn($columnName)) {
                $editor->dropColumnByUnquotedName($columnName);
            }
        }

        $diff = $this->sm->createComparator(new ComparatorConfig()->withReportModifiedIndexes(false))->compareTables($current, $editor->create());

        foreach ($this->platform->getAlterTableSQL($diff) as $sql) {
            $this->addSql($sql);
        }
    }

    protected function dropTableIfExists(Schema $schema, string $tableName): void
    {
        if ($schema->hasTable($tableName)) {
            $this->addSql($this->platform->getDropTableSQL($tableName));
        }
    }

    /**
     * An index with the same name, or of the same kind on the same columns (e.g. created under another name).
     */
    private function hasIndexOn(Table $table, Index $index): bool
    {
        if ($table->hasIndex($index->getObjectName()->getIdentifier()->getValue())) {
            return true;
        }

        $columns = self::columnNames($index);

        foreach ($table->getIndexes() as $existing) {
            if ($existing->getType() === $index->getType() && self::columnNames($existing) === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function columnNames(Index $index): array
    {
        return array_map(
            static fn (Index\IndexedColumn $column): string => strtolower($column->getColumnName()->getIdentifier()->getValue()),
            $index->getIndexedColumns()
        );
    }
}
