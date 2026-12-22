<?php

namespace Dukecity\CommandSchedulerBundle\Migrations\History;

use Doctrine\DBAL\Schema\Schema;
use Dukecity\CommandSchedulerBundle\Migrations\AbstractSchedulerMigration;
use Dukecity\CommandSchedulerBundle\Migrations\SchedulerTables;

/**
 * Table of the option "execution_history".
 */
final class Version20261222000001 extends AbstractSchedulerMigration
{
    public function getDescription(): string
    {
        return 'Command scheduler: create the table scheduled_command_execution (execution_history)';
    }

    public function up(Schema $schema): void
    {
        $this->createOrCompleteTable($schema, SchedulerTables::scheduledCommandExecution());
    }

    public function down(Schema $schema): void
    {
        $this->dropTableIfExists($schema, SchedulerTables::SCHEDULED_COMMAND_EXECUTION);
    }
}
