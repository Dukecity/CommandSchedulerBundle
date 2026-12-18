<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandQueryService;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tests for ScheduledCommandStore.
 */
class ScheduledCommandStoreTest extends WebTestCase
{
    private ScheduledCommandStore $store;
    private ScheduledCommandFactory $factory;
    private EntityManagerInterface $em;
    private AbstractDatabaseTool $databaseTool;
    private static bool $schemaCreated = false;

    protected function setUp(): void
    {
        $client = self::createClient();
        $container = $client->getContainer()->get('test.service_container');
        $this->store = $container->get(ScheduledCommandStore::class);
        $this->factory = $container->get(ScheduledCommandFactory::class);
        $this->em = $container->get('doctrine.orm.entity_manager');
        $this->databaseTool = $container->get(DatabaseToolCollection::class)->get();

        // Sync schema on first run
        if (!self::$schemaCreated) {
            new SchemaTool($this->em)->updateSchema($this->em->getMetadataFactory()->getAllMetadata());
            self::$schemaCreated = true;
        }

        // Load fixtures
        $this->databaseTool->loadFixtures([]);
    }

    public function testServiceIsRegistered(): void
    {
        $this->assertInstanceOf(ScheduledCommandStore::class, $this->store);
    }

    public function testFindEnabledCommandReturnsArray(): void
    {
        $result = $this->store->findEnabledCommand();

        $this->assertIsArray($result);
    }

    public function testFindLockedCommandReturnsArray(): void
    {
        $result = $this->store->findLockedCommand();

        $this->assertIsArray($result);
    }

    public function testFindFailedCommandReturnsArray(): void
    {
        $result = $this->store->findFailedCommand();

        $this->assertIsArray($result);
    }

    public function testFindCommandsToExecuteReturnsArray(): void
    {
        $result = $this->store->findCommandsToExecute();

        $this->assertIsArray($result);
    }

    /**
     * Regression: a command that never ran was scheduled from "now" on every run and never became due.
     */
    public function testFindCommandsToExecuteIncludesNeverExecutedCommandAfterItsFirstCronMatch(): void
    {
        $command = $this->factory->create();
        $command->setName('test-never-executed-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@hourly');
        $command->setCreatedAt(new \DateTimeImmutable('-2 hours'));

        $this->em->persist($command);
        $this->em->flush();

        $this->assertContains($command->getId(), $this->idsOf($this->store->findCommandsToExecute()));
    }

    public function testFindCommandsToExecuteExcludesNewCommandBeforeItsFirstCronMatch(): void
    {
        $command = $this->factory->create();
        $command->setName('test-new-'.uniqid());
        $command->setCommand('cache:clear');
        // created now: the next 1st of January is always ahead
        $command->setCronExpression('0 0 1 1 *');

        $this->em->persist($command);
        $this->em->flush();

        $this->assertNotContains($command->getId(), $this->idsOf($this->store->findCommandsToExecute()));
    }

    public function testFindCommandsToExecuteSkipsInvalidCronExpression(): void
    {
        $command = $this->factory->create();
        $command->setName('test-invalid-cron-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('not a cron');
        $command->setCreatedAt(new \DateTimeImmutable('-2 days'));

        $this->em->persist($command);
        $this->em->flush();

        $this->assertNotContains($command->getId(), $this->idsOf($this->store->findCommandsToExecute()));
    }

    /**
     * @param ScheduledCommandInterface[] $commands
     *
     * @return list<int|null>
     */
    private function idsOf(array $commands): array
    {
        return array_map(static fn (ScheduledCommandInterface $command): ?int => $command->getId(), $commands);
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

    #[IgnoreDeprecations]
    public function testDeprecatedQueryServiceStillWorks(): void
    {
        $queryService = self::getContainer()->get(ScheduledCommandQueryService::class);

        $this->assertInstanceOf(ScheduledCommandStore::class, $queryService);
        $this->assertIsArray($queryService->findCommandsToExecute());
    }

    public function testFindFailedAndTimeoutCommandsReturnsArray(): void
    {
        $result = $this->store->findFailedAndTimeoutCommands(3600);

        $this->assertIsArray($result);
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

    public function testGetNotLockedCommandReturnsNullForLockedCommand(): void
    {
        // Create a locked command
        $command = $this->factory->create();
        $command->setName('test-not-locked-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');
        $command->setLocked(true);

        $this->em->persist($command);
        $this->em->flush();

        $this->em->beginTransaction();
        try {
            $result = $this->store->getNotLockedCommand($command);
            $this->assertNull($result, 'Locked command should return null');
        } finally {
            $this->em->rollback();
        }
    }

    public function testGetNotLockedCommandReturnsCommandForUnlockedCommand(): void
    {
        // Create an unlocked command
        $command = $this->factory->create();
        $command->setName('test-unlocked-'.uniqid());
        $command->setCommand('cache:clear');
        $command->setCronExpression('@daily');
        $command->setLocked(false);

        $this->em->persist($command);
        $this->em->flush();

        $this->em->beginTransaction();
        try {
            $result = $this->store->getNotLockedCommand($command);
            $this->assertInstanceOf(ScheduledCommandInterface::class, $result);
            $this->assertSame($command->getId(), $result->getId());
        } finally {
            $this->em->rollback();
        }
    }
}
