<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandCreatedEvent;
use Dukecity\CommandSchedulerBundle\Exception\InvalidScheduledCommandException;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ScheduledCommandManagerTest extends KernelTestCase
{
    use TypedTestHelpers;

    private ScheduledCommandManager $manager;
    private ScheduledCommandStore $store;
    private ScheduledCommandFactory $factory;
    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        self::bootKernel();
        self::service(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        $this->store = self::service(ScheduledCommandStore::class);
        $this->factory = self::service(ScheduledCommandFactory::class);

        // the real store and validator, a dispatcher that records the events
        $dispatcher = new class($this->dispatched) extends EventDispatcher implements EventDispatcherInterface {
            /** @param list<object> $dispatched */
            public function __construct(private array &$dispatched)
            {
                parent::__construct();
            }

            public function dispatch(object $event, ?string $eventName = null): object
            {
                $this->dispatched[] = $event;

                return $event;
            }
        };
        $this->manager = new ScheduledCommandManager($this->store, self::service(ValidatorInterface::class, 'validator'), $dispatcher);
    }

    private function newCommand(string $name = 'managed'): ScheduledCommandInterface
    {
        return $this->factory->create()
            ->setName($name)
            ->setCommand('debug:router')
            ->setCronExpression('@daily');
    }

    public function testCreateStoresTheCommandAndDispatchesTheCreatedEvent(): void
    {
        $command = $this->newCommand();

        $this->manager->create($command);

        $this->assertNotNull($command->getId());
        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(SchedulerCommandCreatedEvent::class, $this->dispatched[0]);
        $this->assertSame($command, $this->dispatched[0]->getCommand());
    }

    public function testCreateRejectsAnInvalidCommand(): void
    {
        $command = $this->newCommand()->setCronExpression('not a cron')->setCommand('doctrine:query:sql');

        try {
            $this->manager->create($command);
            $this->fail('expected InvalidScheduledCommandException');
        } catch (InvalidScheduledCommandException $e) {
            $paths = [];
            foreach ($e->getViolations() as $violation) {
                $paths[] = $violation->getPropertyPath();
            }
            $this->assertEqualsCanonicalizing(['cronExpression', 'command'], $paths);
            $this->assertSame($command, $e->getScheduledCommand());
        }

        $this->assertNull($this->store->findByName('managed'));
        $this->assertSame([], $this->dispatched);
    }

    public function testCreateRejectsADuplicateNameOnce(): void
    {
        $violations = $this->manager->validate($this->newCommand('CommandTestOne'));

        // the UniqueEntity constraint of the bundle entity reports it, the manager doesn't add a second violation
        $this->assertCount(1, $violations);
        $this->assertSame('name', $violations->get(0)->getPropertyPath());
    }

    public function testUpdateRejectsRenamingToAnExistingName(): void
    {
        $command = $this->store->findByName('CommandTestTwo');
        $this->assertNotNull($command);
        $command->setName('CommandTestOne');

        $this->expectException(InvalidScheduledCommandException::class);
        $this->expectExceptionMessage(ScheduledCommandManager::DUPLICATE_NAME_MESSAGE);

        $this->manager->update($command);
    }

    public function testUpdateStoresValidChanges(): void
    {
        $command = $this->store->findByName('CommandTestOne');
        $this->assertNotNull($command);

        $this->manager->update($command->setCronExpression('@hourly'));
        $this->store->clear();

        $this->assertSame('@hourly', $this->store->findByName('CommandTestOne')?->getCronExpression());
        $this->assertSame([], $this->dispatched);
    }

    public function testCreateAndUpdateCheckWhetherTheCommandIsStored(): void
    {
        $stored = $this->store->findByName('CommandTestOne');
        $this->assertNotNull($stored);

        try {
            $this->manager->create($stored);
            $this->fail('expected LogicException');
        } catch (\LogicException) {
        }

        $this->expectException(\LogicException::class);
        $this->manager->update($this->newCommand());
    }
}
