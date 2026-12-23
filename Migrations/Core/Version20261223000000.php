<?php

namespace Dukecity\CommandSchedulerBundle\Migrations\Core;

use Doctrine\DBAL\Schema\Schema;
use Dukecity\CommandSchedulerBundle\Migrations\AbstractSchedulerMigration;
use Dukecity\CommandSchedulerBundle\Migrations\SchedulerTables;

/**
 * Columns "timeout" and "catch_up" of the table "scheduled_command" (timeout and missed-run policy per command).
 */
final class Version20261223000000 extends AbstractSchedulerMigration
{
    public function getDescription(): string
    {
        return 'Command scheduler: add the columns timeout and catch_up to scheduled_command';
    }

    public function up(Schema $schema): void
    {
        $this->createOrCompleteTable($schema, SchedulerTables::scheduledCommand());
    }

    public function down(Schema $schema): void
    {
        $this->dropColumnsIfExist($schema, SchedulerTables::SCHEDULED_COMMAND, 'timeout', 'catch_up');
    }
}
