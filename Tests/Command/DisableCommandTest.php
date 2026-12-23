<?php

namespace App\Tests\Command;

use Doctrine\Persistence\Mapping\MappingException;
use Dukecity\CommandSchedulerBundle\Command\DisableCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Tests\Command\AbstractCommandTestCase;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;

/**
 * Class DisableCommandTest.
 */
class DisableCommandTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    /**
     * Test scheduler:disable --all.
     */
    public function testDisableAll(): void
    {
        // DataFixtures create 5 records
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(DisableCommand::class, ['--all' => true])->getDisplay());

        $this->assertStringContainsString('Scheduled Command "CommandTestOne" has been disabled.', $output);
        $this->assertStringContainsString('Scheduled Command "CommandTestFive" has been disabled.', $output);

        $this->em->clear();
        foreach ($this->em->getRepository(ScheduledCommand::class)->findAll() as $command) {
            $this->assertTrue($command->isDisabled(), $command->getName());
        }
    }

    public function testDisableWithoutNameOrAllFails(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(DisableCommand::class, [], [], 1)->getDisplay());

        $this->assertStringContainsString('Either the name of a scheduled command or the --all option must be set.', $output);
    }

    public function testDisableUnknownNameFails(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(DisableCommand::class, ['name' => 'does-not-exist'], [], 1)->getDisplay());

        $this->assertStringContainsString('Scheduled Command with name "does-not-exist" not found.', $output);
    }

    /**
     * Test scheduler:disable with given command name.
     */
    public function testDisableByName(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(DisableCommand::class, ['name' => 'CommandTestFive'])->getDisplay();

        $this->assertStringContainsString('CommandTestFive', $output);

        try {
            $this->em->clear();
        } catch (MappingException $e) {
            echo 'Error with Mapping '.$e->getMessage();
        }
        $two = self::findCommandByName('CommandTestFive', $this->em);

        $this->assertTrue($two->isDisabled());
    }
}
