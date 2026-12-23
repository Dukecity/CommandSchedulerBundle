<?php

namespace Dukecity\CommandSchedulerBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * A trigger that makes every INSERT or UPDATE of a table fail: tests the handling of database errors on SQLite, MySQL
 * and PostgreSQL. The trigger is removed in tearDown() (triggers survive the purge of the fixtures on MySQL and
 * PostgreSQL).
 */
trait RefusingTrigger
{
    /** @var list<array{Connection, string, string}> */
    private array $refusingTriggers = [];

    /**
     * @param 'INSERT'|'UPDATE' $event
     */
    private function refuseWrites(Connection $connection, string $table, string $event): void
    {
        $name = 'refuse_'.strtolower($event).'_'.$table;
        $platform = $connection->getDatabasePlatform();

        $statements = match (true) {
            $platform instanceof SQLitePlatform => [
                "CREATE TRIGGER $name BEFORE $event ON $table BEGIN SELECT RAISE(ABORT, 'refused'); END",
            ],
            $platform instanceof AbstractMySQLPlatform => [
                "CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'",
            ],
            $platform instanceof PostgreSQLPlatform => [
                "CREATE OR REPLACE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'refused'; END \$\$",
                "CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW EXECUTE FUNCTION {$name}()",
            ],
            default => throw new \LogicException('No refusing trigger for '.$platform::class),
        };

        foreach ($statements as $sql) {
            $connection->executeStatement($sql);
        }

        $this->refusingTriggers[] = [$connection, $table, $name];
    }

    #[\PHPUnit\Framework\Attributes\After]
    protected function removeRefusingTriggers(): void
    {
        foreach ($this->refusingTriggers as [$connection, $table, $name]) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $connection->executeStatement("DROP TRIGGER IF EXISTS $name ON $table");
                $connection->executeStatement("DROP FUNCTION IF EXISTS {$name}()");
            } else {
                $connection->executeStatement("DROP TRIGGER IF EXISTS $name");
            }
        }

        $this->refusingTriggers = [];
    }
}
