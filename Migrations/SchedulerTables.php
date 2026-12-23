<?php

namespace Dukecity\CommandSchedulerBundle\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * The tables of the bundle entities, as their Doctrine mapping defines them (checked by a test).
 * Built with the DBAL schema API, so the migrations work on every database platform.
 *
 * @internal
 */
final class SchedulerTables
{
    public const string SCHEDULED_COMMAND = 'scheduled_command';
    public const string SCHEDULED_COMMAND_EXECUTION = 'scheduled_command_execution';

    /**
     * Table of Entity\ScheduledCommand.
     */
    public static function scheduledCommand(): Table
    {
        return Table::editor()
            ->setUnquotedName(self::SCHEDULED_COMMAND)
            ->setColumns(
                self::column('id', Types::INTEGER)->setAutoincrement(true)->create(),
                self::column('version', Types::INTEGER)->setDefaultValue(1)->create(),
                self::column('created_at', Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
                self::column('name', Types::STRING)->setLength(150)->create(),
                self::column('command', Types::STRING)->setLength(200)->create(),
                self::column('arguments', Types::TEXT)->setNotNull(false)->create(),
                self::column('cron_expression', Types::STRING)->setLength(200)->setNotNull(false)->create(),
                self::column('last_execution', Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
                self::column('last_return_code', Types::INTEGER)->setNotNull(false)->create(),
                self::column('log_file', Types::STRING)->setLength(150)->setNotNull(false)->create(),
                self::column('priority', Types::INTEGER)->create(),
                self::column('execute_immediately', Types::BOOLEAN)->create(),
                self::column('disabled', Types::BOOLEAN)->create(),
                self::column('locked', Types::BOOLEAN)->create(),
                self::column('ping_back_url', Types::STRING)->setLength(255)->setNotNull(false)->create(),
                self::column('ping_back_failed_url', Types::STRING)->setLength(255)->setNotNull(false)->create(),
                self::column('notes', Types::TEXT)->setDefaultValue('')->create(),
                self::column('tags', Types::JSON)->setNotNull(false)->create(),
                self::column('timeout', Types::INTEGER)->setNotNull(false)->create(),
                self::column('catch_up', Types::BOOLEAN)->setDefaultValue(true)->create(),
                self::column('defined_in_code', Types::BOOLEAN)->setDefaultValue(false)->create(),
                self::column('retries', Types::INTEGER)->setDefaultValue(0)->create(),
                self::column('retry_delay', Types::INTEGER)->setDefaultValue(60)->create(),
                self::column('retry_count', Types::INTEGER)->setDefaultValue(0)->create(),
                self::column('retry_at', Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            // the name Doctrine generates for the unique "name" column
            ->addIndex(Index::editor()->setUnquotedName('UNIQ_EA0DBC905E237E06')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('name')->create())
            ->create();
    }

    /**
     * Table of Entity\History\ScheduledCommandExecution (option "execution_history").
     */
    public static function scheduledCommandExecution(): Table
    {
        return Table::editor()
            ->setUnquotedName(self::SCHEDULED_COMMAND_EXECUTION)
            ->setColumns(
                self::column('id', Types::INTEGER)->setAutoincrement(true)->create(),
                self::column('scheduled_command_id', Types::INTEGER)->create(),
                self::column('name', Types::STRING)->setLength(150)->create(),
                self::column('command', Types::STRING)->setLength(200)->create(),
                self::column('started_at', Types::DATETIME_IMMUTABLE)->create(),
                self::column('finished_at', Types::DATETIME_IMMUTABLE)->create(),
                self::column('status', Types::STRING)->setLength(30)->create(),
                self::column('return_code', Types::INTEGER)->create(),
                self::column('message', Types::TEXT)->setNotNull(false)->create(),
                self::column('hostname', Types::STRING)->setLength(255)->setNotNull(false)->create(),
                self::column('output', Types::TEXT)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->addIndex(Index::editor()->setUnquotedName('scheduled_command_execution_command_idx')->setUnquotedColumnNames('scheduled_command_id', 'id')->create())
            ->create();
    }

    /**
     * @param non-empty-string $name
     */
    private static function column(string $name, string $type): ColumnEditor
    {
        return Column::editor()->setUnquotedName($name)->setTypeName($type);
    }
}
