<?php

namespace App\Tests\DependencyInjection;

use Dukecity\CommandSchedulerBundle\Controller\ApiController;
use Dukecity\CommandSchedulerBundle\Controller\ApiV2Controller;
use Dukecity\CommandSchedulerBundle\Controller\DetailController;
use Dukecity\CommandSchedulerBundle\Controller\ListController;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The bundle's services are private (inject them, autowiring by class name works); only the controllers are public.
 */
class ServiceVisibilityTest extends KernelTestCase
{
    public function testServicesArePrivate(): void
    {
        $container = self::bootKernel()->getContainer();

        foreach ([ScheduledCommandStore::class, ScheduledCommandManager::class, ScheduledCommandLocker::class, CommandPolicy::class, CommandParser::class, CommandSchedulerExecution::class] as $id) {
            $this->assertFalse($container->has($id), $id.' must not be public');
        }
    }

    public function testControllersArePublic(): void
    {
        $container = self::bootKernel()->getContainer();

        foreach ([ApiController::class, ApiV2Controller::class, DetailController::class, ListController::class] as $id) {
            $this->assertTrue($container->has($id), $id);
        }
    }
}
