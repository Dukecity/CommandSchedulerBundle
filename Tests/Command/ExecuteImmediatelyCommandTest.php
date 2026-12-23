<?php

namespace App\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\ExecuteImmediatelyCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Tests\Command\AbstractCommandTestCase;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;

class ExecuteImmediatelyCommandTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    public function testSingleName(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(ExecuteImmediatelyCommand::class, ['names' => ['CommandTestOne']])->getDisplay());

        $this->assertStringContainsString('Scheduled Command "CommandTestOne" will be executed on the next scheduler run.', $output);

        $this->em->clear();
        $this->assertTrue($this->find('CommandTestOne')->isExecuteImmediately());
        $this->assertFalse($this->find('CommandTestTwo')->isExecuteImmediately());
    }

    public function testMultipleNames(): void
    {
        $this->loadScheduledCommandFixtures();

        $this->executeCommand(ExecuteImmediatelyCommand::class, ['names' => ['CommandTestOne', 'CommandTestTwo']]);

        $this->em->clear();
        $this->assertTrue($this->find('CommandTestOne')->isExecuteImmediately());
        $this->assertTrue($this->find('CommandTestTwo')->isExecuteImmediately());
    }

    public function testDisabledCommandIsSkipped(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(ExecuteImmediatelyCommand::class, ['names' => ['CommandTestThree', 'CommandTestOne']])->getDisplay());

        $this->assertStringContainsString('Skipping: Scheduled Command "CommandTestThree" is disabled.', $output);

        $this->em->clear();
        $this->assertFalse($this->find('CommandTestThree')->isExecuteImmediately());
        $this->assertTrue($this->find('CommandTestOne')->isExecuteImmediately());
    }

    public function testAll(): void
    {
        $this->loadScheduledCommandFixtures();

        $this->executeCommand(ExecuteImmediatelyCommand::class, ['--all' => true]);

        $this->em->clear();
        foreach ($this->em->getRepository(ScheduledCommand::class)->findAll() as $command) {
            $this->assertSame(!$command->isDisabled(), $command->isExecuteImmediately(), $command->getName());
        }
    }

    public function testWithoutNameOrAllFails(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(ExecuteImmediatelyCommand::class, [], [], 1)->getDisplay());

        $this->assertStringContainsString('Either the name of at least one scheduled command or the --all option must be set.', $output);
    }

    public function testUnknownNameFailsWithoutChanges(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(ExecuteImmediatelyCommand::class, ['names' => ['CommandTestOne', 'does-not-exist']], [], 1)->getDisplay());

        $this->assertStringContainsString('Scheduled Command(s) not found: "does-not-exist".', $output);

        $this->em->clear();
        $this->assertFalse($this->find('CommandTestOne')->isExecuteImmediately());
    }

    private function find(string $name): ScheduledCommand
    {
        return self::findCommandByName($name, $this->em);
    }
}
