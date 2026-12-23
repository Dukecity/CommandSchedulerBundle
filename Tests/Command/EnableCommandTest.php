<?php

namespace App\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\DisableCommand;
use Dukecity\CommandSchedulerBundle\Command\EnableCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Tests\Command\AbstractCommandTestCase;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;

class EnableCommandTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    /**
     * After "scheduler:disable --all" (e.g. during an incident) the commands can be enabled again from the CLI.
     */
    public function testEnableAllAfterDisableAll(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->executeCommand(DisableCommand::class, ['--all' => true]);

        $output = $this->normalize($this->executeCommand(EnableCommand::class, ['--all' => true])->getDisplay());

        $this->assertStringContainsString('Scheduled Command "CommandTestOne" has been enabled.', $output);
        $this->assertStringContainsString('Scheduled Command "CommandTestThree" has been enabled.', $output);

        $this->em->clear();
        foreach ($this->em->getRepository(ScheduledCommand::class)->findAll() as $command) {
            $this->assertFalse($command->isDisabled(), $command->getName());
        }
    }

    public function testEnableByName(): void
    {
        // fixture 3 is disabled
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(EnableCommand::class, ['name' => 'CommandTestThree'])->getDisplay());

        $this->assertStringContainsString('Scheduled Command "CommandTestThree" has been enabled.', $output);
        $this->em->clear();
        $this->assertFalse(self::findCommandByName('CommandTestThree', $this->em)->isDisabled());
    }

    public function testEnableAnEnabledCommand(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(EnableCommand::class, ['name' => 'CommandTestOne'])->getDisplay());

        $this->assertStringContainsString('Scheduled Command "CommandTestOne" is already enabled.', $output);
    }

    /**
     * An enabled command with an invalid schedule would still never run: say so.
     */
    public function testEnableWarnsAboutAnInvalidSchedule(): void
    {
        $this->loadScheduledCommandFixtures();
        self::findCommandByName('CommandTestThree', $this->em)->setCronExpression('0 0 30 2 *');
        $this->em->flush();

        $output = $this->normalize($this->executeCommand(EnableCommand::class, ['name' => 'CommandTestThree'])->getDisplay());

        $this->assertStringContainsString('has an invalid schedule ("0 0 30 2 *")', $output);
    }

    public function testEnableWithoutNameOrAllFails(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(EnableCommand::class, [], [], 1)->getDisplay());

        $this->assertStringContainsString('Either the name of a scheduled command or the --all option must be set.', $output);
    }

    public function testEnableUnknownNameFails(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(EnableCommand::class, ['name' => 'does-not-exist'], [], 1)->getDisplay());

        $this->assertStringContainsString('Scheduled Command with name "does-not-exist" not found.', $output);
    }
}
