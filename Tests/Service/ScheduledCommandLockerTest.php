<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\UnlockResult;
use Dukecity\CommandSchedulerBundle\Tests\RefusingTrigger;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ScheduledCommandLockerTest extends KernelTestCase
{
    use RefusingTrigger;
    use TypedTestHelpers;

    private ScheduledCommandStore $store;
    private ScheduledCommandLocker $locker;

    protected function setUp(): void
    {
        self::bootKernel();
        self::service(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        $this->store = self::service(ScheduledCommandStore::class);
        $this->locker = self::service(ScheduledCommandLocker::class);
    }

    private function reload(string $name): ScheduledCommandInterface
    {
        $this->store->clear();
        $command = $this->store->findByName($name);
        $this->assertNotNull($command);

        return $command;
    }

    public function testAcquireLocksAndStartsTheCommand(): void
    {
        $before = new \DateTimeImmutable('-1 second');

        $locked = $this->locker->acquire($this->reload('CommandTestOne'));

        $this->assertNotNull($locked);
        $command = $this->reload('CommandTestOne');
        $this->assertTrue($command->isLocked());
        $this->assertGreaterThanOrEqual($before, $command->getLastExecution());
    }

    public function testAcquireReturnsNullIfLockedByAnotherProcess(): void
    {
        $command = $this->reload('CommandTestOne');
        $lastExecution = $command->getLastExecution();

        // another process locks it after we loaded it
        $this->store->getEntityManager()->getConnection()->executeStatement(
            'UPDATE scheduled_command SET locked = TRUE WHERE id = ?',
            [$command->getId()]
        );

        $this->assertNull($this->locker->acquire($command));
        $this->assertEquals($lastExecution, $this->reload('CommandTestOne')->getLastExecution());
    }

    public function testTryAcquireTellsWhyTheCommandIsNotLocked(): void
    {
        $command = $this->reload('CommandTestOne');
        $connection = $this->store->getEntityManager()->getConnection();

        $connection->executeStatement('UPDATE scheduled_command SET locked = TRUE WHERE id = ?', [$command->getId()]);
        $this->assertSame(ExecutionStatus::Locked, $this->locker->tryAcquire($command, onlyIfDue: true));
        // the row lock is given back: no transaction stays open
        $this->assertFalse($connection->isTransactionActive());

        $connection->executeStatement('DELETE FROM scheduled_command WHERE id = ?', [$command->getId()]);
        $this->assertSame(ExecutionStatus::Skipped, $this->locker->tryAcquire($command, onlyIfDue: true));
    }

    /**
     * The current row decides, not the (stale) entity selected earlier.
     */
    public function testTryAcquireOnlyIfDue(): void
    {
        $command = $this->reload('CommandTestFour');
        $this->store->getEntityManager()->getConnection()->executeStatement(
            'UPDATE scheduled_command SET disabled = TRUE, version = version + 1 WHERE id = ?',
            [$command->getId()]
        );

        $this->assertSame(ExecutionStatus::Skipped, $this->locker->tryAcquire($command, onlyIfDue: true));
        $this->assertFalse($this->reload('CommandTestFour')->isLocked());

        // without onlyIfDue (an explicit run) the schedule doesn't matter
        $this->assertInstanceOf(ScheduledCommandInterface::class, $this->locker->tryAcquire($this->reload('CommandTestFour')));
        $this->assertTrue($this->reload('CommandTestFour')->isLocked());
    }

    public function testTryAcquireSkipsAnInvalidSchedule(): void
    {
        $command = $this->reload('CommandTestFour');
        $this->store->getEntityManager()->getConnection()->executeStatement(
            "UPDATE scheduled_command SET cron_expression = '0 0 30 2 *', execute_immediately = FALSE, version = version + 1 WHERE id = ?",
            [$command->getId()]
        );

        $this->assertSame(ExecutionStatus::Skipped, $this->locker->tryAcquire($command, onlyIfDue: true));
    }

    public function testReleaseStoresTheResultAndUnlocks(): void
    {
        $command = $this->reload('CommandTestFour'); // execute immediately
        $this->store->getEntityManager()->getConnection()->executeStatement('UPDATE scheduled_command SET retries = 3 WHERE id = ?', [$command->getId()]);
        $locked = $this->locker->acquire($this->reload('CommandTestFour'));
        $this->assertNotNull($locked);

        $this->locker->release((int) $command->getId(), 42);

        $command = $this->reload('CommandTestFour');
        $this->assertSame(42, $command->getLastReturnCode());
        $this->assertFalse($command->isLocked());
        $this->assertFalse($command->isExecuteImmediately());
        // not retryable unless the caller says so, even with retries left
        $this->assertNull($command->getRetryAt());
    }

    public function testReleaseOfARemovedCommandDoesNothing(): void
    {
        $command = $this->reload('CommandTestOne');
        $id = (int) $command->getId();
        $this->store->remove($command);

        $this->locker->release($id, 0);

        $this->assertNull($this->store->find($id));
    }

    public function testUnlock(): void
    {
        $locked = $this->reload('CommandTestTwo'); // locked, started 2 days ago

        $this->assertSame(UnlockResult::NotExpired, $this->locker->unlock($locked, 3 * 86400));
        $this->assertTrue($locked->isLocked());

        $this->assertSame(UnlockResult::Unlocked, $this->locker->unlock($locked, 3600));
        $this->assertFalse($locked->isLocked());

        $this->assertSame(UnlockResult::NotLocked, $this->locker->unlock($locked));
    }

    public function testUnlockWithoutTimeoutIsUnconditional(): void
    {
        $locked = $this->reload('CommandTestTwo');
        $locked->setLastExecution(new \DateTimeImmutable());

        $this->assertSame(UnlockResult::Unlocked, $this->locker->unlock($locked));
        $this->assertFalse($locked->isLocked());
    }

    public function testUnlockIsNotFlushed(): void
    {
        $this->locker->unlock($this->reload('CommandTestTwo'));

        $this->assertTrue($this->reload('CommandTestTwo')->isLocked());
    }

    /**
     * A database error while locking: the command must not run without its lock.
     */
    public function testDatabaseErrorWhileLocking(): void
    {
        $command = $this->reload('CommandTestOne');
        $connection = $this->store->getEntityManager()->getConnection();
        $this->refuseWrites($connection, 'scheduled_command', 'UPDATE');

        $this->assertSame(ExecutionStatus::Locked, $this->locker->tryAcquire($command));

        $this->assertFalse($connection->isTransactionActive(), 'rolled back');
        $this->assertEquals(0, $connection->fetchOne('SELECT locked FROM scheduled_command WHERE id = ?', [$command->getId()]));
    }

    /**
     * The row lock (SELECT ... FOR UPDATE) of another process: the command is not locked a second time. SQLite has no
     * row locks (the whole database is locked): the test runs on MySQL and PostgreSQL.
     */
    public function testRowLockedByAnotherConnectionIsNotAcquired(): void
    {
        $connection = $this->store->getEntityManager()->getConnection();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            $this->markTestSkipped('SQLite has no row locks: run with TEST_DATABASE_URL (MySQL, PostgreSQL).');
        }

        $command = $this->reload('CommandTestOne');
        $other = DriverManager::getConnection($connection->getParams());
        $other->beginTransaction();

        try {
            $other->fetchOne('SELECT id FROM scheduled_command WHERE id = ? FOR UPDATE', [$command->getId()]);

            // wait 1 second for the row lock instead of the server default (50 s on MySQL, forever on PostgreSQL)
            $connection->executeStatement($platform instanceof PostgreSQLPlatform ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');

            $this->assertSame(ExecutionStatus::Locked, $this->locker->tryAcquire($command));
        } finally {
            $other->rollBack();
            $other->close();
            $connection->executeStatement($platform instanceof PostgreSQLPlatform ? 'RESET lock_timeout' : 'SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }

        // free again: it is locked now
        $this->store->clear();
        $this->assertInstanceOf(ScheduledCommandInterface::class, $this->locker->tryAcquire($this->reload('CommandTestOne')));
    }
}
