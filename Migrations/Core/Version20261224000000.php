<?php

namespace Dukecity\CommandSchedulerBundle\Migrations\Core;

use Doctrine\DBAL\Schema\Schema;
use Dukecity\CommandSchedulerBundle\Migrations\AbstractSchedulerMigration;
use Dukecity\CommandSchedulerBundle\Migrations\SchedulerTables;

/**
 * Column "defined_in_code" of the table "scheduled_command": commands managed by scheduler:sync.
 */
final class Version20261224000000 extends AbstractSchedulerMigration
{
    public function getDescription(): string
    {
        return 'Command scheduler: add the column defined_in_code to scheduled_command';
    }

    public function up(Schema $schema): void
    {
        $this->createOrCompleteTable($schema, SchedulerTables::scheduledCommand());
    }

    public function down(Schema $schema): void
    {
        $this->dropColumnsIfExist($schema, SchedulerTables::SCHEDULED_COMMAND, 'defined_in_code');
    }
}
