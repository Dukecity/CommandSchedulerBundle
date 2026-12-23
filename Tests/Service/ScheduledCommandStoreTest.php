<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tests for ScheduledCommandStore.
 */
class ScheduledCommandStoreTest extends WebTestCase
{
    use TypedTestHelpers;

    private ScheduledCommandStore $store;
    private ScheduledCommandFactory $factory;
    private EntityManagerInterface $em;
    private AbstractDatabaseTool $databaseTool;
    private static bool $schemaCreated = false;

    protected function setUp(): void
    {
        $client = self::createClient();
        $this->store = self::service(ScheduledCommandStore::class);
        $this->factory = self::service(ScheduledCommandFactory::class);
        $this->em = self::service(EntityManagerInterface::class, 'doctrine.orm.entity_manager');
        $this->databaseTool = self::service(DatabaseToolCollection::class)->get();

        // Sync schema on first run
        if (!self::$schemaCreated) {
            new SchemaTool($this->em)->updateSchema($this->em->getMetadataFactory()->getAllMetadata());
            self::$schemaCreated = true;
        }

        // Load fixtures
        $this->databaseTool->loadFixtures([]);
    }

    public function testFindAndFindByName(): void
    {
        $command = $this->factory->create();
        $command->setName('test-find-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');
        $this->store->save($command);
        $this->store->clear();

        $byId = $this->store->find((int) $command->getId());
        $this->assertNotNull($byId);
        $this->assertSame($command->getName(), $byId->getName());
        $this->assertSame($byId, $this->store->findByName((string) $command->getName()));

        $this->assertNull($this->store->find(PHP_INT_MAX));
        $this->assertNull($this->store->findByName('does-not-exist'));
    }

    public function testFindAllListsEnabledCommandsFirstThenByPriority(): void
    {
        foreach ([['low', 1, false], ['high', 9, false], ['disabled-high', 99, true]] as [$name, $priority, $disabled]) {
            $command = $this->factory->create();
            $command->setName('test-order-'.$name.'-'.uniqid());
            $command->setCommand('cache:clear');
            $command->setCronExpression('@daily');
            $command->setPriority($priority);
            $command->setDisabled($disabled);
            $this->em->persist($command);
        }
        $this->em->flush();

        $all = $this->store->findAll();
        $keys = array_map(
            static fn (ScheduledCommandInterface $command): array => [(bool) $command->isDisabled(), -$command->getPriority()],
            $all
        );
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys);

        $enabled = $this->store->findAll(includeDisabled: false);
        $this->assertNotEmpty($enabled);
        $this->assertCount(count(array_filter($all, static fn (ScheduledCommandInterface $c): bool => !$c->isDisabled())), $enabled);
    }

    public function testSaveAndRemove(): void
    {
        $command = $this->factory->create();
        $command->setName('test-save-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');

        $this->store->save($command);
        $id = (int) $command->getId();
        $this->assertNotNull($this->store->find($id));

        $this->store->remove($command);
        $this->store->clear();
        $this->assertNull($this->store->find($id));
    }

    public function testFindEnabledCommandExcludesDisabled(): void
    {
        // Create a disabled command
        $command = $this->factory->create();
        $command->setName('test-disabled-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');
        $command->setDisabled(true);

        $this->em->persist($command);
        $this->em->flush();

        $result = $this->store->findEnabledCommand();

        $foundDisabled = false;
        foreach ($result as $cmd) {
            if ($cmd->getId() === $command->getId()) {
                $foundDisabled = true;
                break;
            }
        }

        $this->assertFalse($foundDisabled, 'Disabled command should not be in enabled list');
    }

    public function testFindEnabledCommandExcludesLocked(): void
    {
        // Create a locked command
        $command = $this->factory->create();
        $command->setName('test-locked-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');
        $command->setLocked(true);

        $this->em->persist($command);
        $this->em->flush();

        $result = $this->store->findEnabledCommand();

        $foundLocked = false;
        foreach ($result as $cmd) {
            if ($cmd->getId() === $command->getId()) {
                $foundLocked = true;
                break;
            }
        }

        $this->assertFalse($foundLocked, 'Locked command should not be in enabled list');
    }

    public function testFindLockedCommandFindsLockedCommands(): void
    {
        // Create a locked command
        $command = $this->factory->create();
        $command->setName('test-find-locked-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');
        $command->setLocked(true);
        $command->setDisabled(false);

        $this->em->persist($command);
        $this->em->flush();

        $result = $this->store->findLockedCommand();

        $foundLocked = false;
        foreach ($result as $cmd) {
            if ($cmd->getId() === $command->getId()) {
                $foundLocked = true;
                break;
            }
        }

        $this->assertTrue($foundLocked, 'Locked command should be found');
    }

    public function testFindFailedCommandFindsFailedCommands(): void
    {
        // Create a failed command
        $command = $this->factory->create();
        $command->setName('test-failed-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');
        $command->setLastReturnCode(1); // Non-zero = failed
        $command->setDisabled(false);

        $this->em->persist($command);
        $this->em->flush();

        $result = $this->store->findFailedCommand();

        $foundFailed = false;
        foreach ($result as $cmd) {
            if ($cmd->getId() === $command->getId()) {
                $foundFailed = true;
                break;
            }
        }

        $this->assertTrue($foundFailed, 'Failed command should be found');
    }

    /**
     * SELECT ... FOR UPDATE returns the command locked or not (the caller decides), with the values of the row.
     */
    public function testFindForUpdateReturnsLockedAndUnlockedCommands(): void
    {
        foreach ([true, false] as $locked) {
            $command = $this->factory->create();
            $command->setName('test-for-update-'.uniqid());
            $command->setCommand('cache:clear');
            $command->setCronExpression('@daily');
            $command->setLocked($locked);
            $this->em->persist($command);
            $this->em->flush();

            $this->em->beginTransaction();
            try {
                $result = $this->store->findForUpdate($command);
                $this->assertNotNull($result);
                $this->assertSame($command->getId(), $result->getId());
                $this->assertSame($locked, $result->isLocked());
            } finally {
                $this->em->rollback();
            }
        }
    }

    /**
     * The managed entity is refreshed: another process may have locked the command since it was loaded.
     */
    public function testFindForUpdateRefreshesAManagedCommand(): void
    {
        $command = $this->factory->create();
        $command->setName('test-refresh-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');
        $this->em->persist($command);
        $this->em->flush();

        $this->em->getConnection()->executeStatement('UPDATE scheduled_command SET locked = TRUE WHERE id = ?', [$command->getId()]);
        $this->assertFalse($command->isLocked(), 'the loaded entity still has the old value');

        $this->em->beginTransaction();
        try {
            $this->assertTrue($this->store->findForUpdate($command)?->isLocked());
        } finally {
            $this->em->rollback();
        }
    }

    public function testScheduledCommandClass(): void
    {
        $this->assertSame(ScheduledCommand::class, $this->store->getScheduledCommandClass());
    }
}
