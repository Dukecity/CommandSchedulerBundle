<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Repository\ScheduledCommandRepository;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The deprecated repository methods still work until they are removed.
 */
class ScheduledCommandRepositoryTest extends KernelTestCase
{
    /**
     * A command flagged "execute immediately" used to be returned as the array of the commands sorted before it.
     */
    public function testFindAllSortedByNextRuntimeReturnsOnlyCommands(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine')->getManager();
        $one = $em->find(ScheduledCommand::class, 1);
        $one->setExecuteImmediately(true);
        $em->flush();

        /** @var ScheduledCommandRepository $repository */
        $repository = $em->getRepository(ScheduledCommand::class);
        $commands = $repository->findAllSortedByNextRuntime();

        $this->assertCount(count($repository->findAll()), $commands);
        $this->assertContainsOnlyInstancesOf(ScheduledCommandInterface::class, $commands);
        $this->assertContains($one, $commands);
    }
}
