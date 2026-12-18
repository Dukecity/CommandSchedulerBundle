<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\UnlockResult;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ScheduledCommandLockerTest extends KernelTestCase
{
    private ScheduledCommandStore $store;
    private ScheduledCommandLocker $locker;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        $this->store = $container->get(ScheduledCommandStore::class);
        $this->locker = $container->get(ScheduledCommandLocker::class);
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
            'UPDATE scheduled_command SET locked = 1 WHERE id = ?',
            [$command->getId()]
        );

        $this->assertNull($this->locker->acquire($command));
        $this->assertEquals($lastExecution, $this->reload('CommandTestOne')->getLastExecution());
    }

    public function testReleaseStoresTheResultAndUnlocks(): void
    {
        $command = $this->reload('CommandTestFour'); // execute immediately
        $locked = $this->locker->acquire($command);
        $this->assertNotNull($locked);

        $this->locker->release((int) $command->getId(), 42);

        $command = $this->reload('CommandTestFour');
        $this->assertSame(42, $command->getLastReturnCode());
        $this->assertFalse($command->isLocked());
        $this->assertFalse($command->isExecuteImmediately());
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
}
