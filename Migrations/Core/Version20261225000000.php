<?php

namespace Dukecity\CommandSchedulerBundle\Migrations\Core;

use Doctrine\DBAL\Schema\Schema;
use Dukecity\CommandSchedulerBundle\Migrations\AbstractSchedulerMigration;
use Dukecity\CommandSchedulerBundle\Migrations\SchedulerTables;

/**
 * Columns "retries", "retry_delay", "retry_count" and "retry_at" of the table "scheduled_command" (retry policy).
 */
final class Version20261225000000 extends AbstractSchedulerMigration
{
    public function getDescription(): string
    {
        return 'Command scheduler: add the retry columns to scheduled_command';
    }

    public function up(Schema $schema): void
    {
        $this->createOrCompleteTable($schema, SchedulerTables::scheduledCommand());
    }

    public function down(Schema $schema): void
    {
        $this->dropColumnsIfExist($schema, SchedulerTables::SCHEDULED_COMMAND, 'retries', 'retry_delay', 'retry_count', 'retry_at');
    }
}
