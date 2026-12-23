<?php

namespace Dukecity\CommandSchedulerBundle\Migrations\History;

use Doctrine\DBAL\Schema\Schema;
use Dukecity\CommandSchedulerBundle\Migrations\AbstractSchedulerMigration;
use Dukecity\CommandSchedulerBundle\Migrations\SchedulerTables;

/**
 * Column "output" of the table "scheduled_command_execution": the end of the output (execution_history.output_length).
 */
final class Version20261224000001 extends AbstractSchedulerMigration
{
    public function getDescription(): string
    {
        return 'Command scheduler: add the column output to scheduled_command_execution (execution_history)';
    }

    public function up(Schema $schema): void
    {
        $this->createOrCompleteTable($schema, SchedulerTables::scheduledCommandExecution());
    }

    public function down(Schema $schema): void
    {
        $this->dropColumnsIfExist($schema, SchedulerTables::SCHEDULED_COMMAND_EXECUTION, 'output');
    }
}
