<?php

namespace Dukecity\CommandSchedulerBundle\Migrations\Core;

use Doctrine\DBAL\Schema\Schema;
use Dukecity\CommandSchedulerBundle\Migrations\AbstractSchedulerMigration;
use Dukecity\CommandSchedulerBundle\Migrations\SchedulerTables;

/**
 * Baseline of the table "scheduled_command" (bundle 7.0): creates it, or adds what an older version lacks
 * (e.g. "tags", "notes", "version").
 */
final class Version20261222000000 extends AbstractSchedulerMigration
{
    public function getDescription(): string
    {
        return 'Command scheduler: create or complete the table scheduled_command';
    }

    public function up(Schema $schema): void
    {
        $this->createOrCompleteTable($schema, SchedulerTables::scheduledCommand());
    }

    public function down(Schema $schema): void
    {
        // the table may have existed before (created by an older version of the bundle): never drop it
        $this->throwIrreversibleMigrationException('The table scheduled_command is kept, drop it manually.');
    }
}
