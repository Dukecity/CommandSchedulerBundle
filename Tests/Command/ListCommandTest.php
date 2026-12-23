<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\ListCommand;

/**
 * Class ListCommandTest.
 */
class ListCommandTest extends AbstractCommandTestCase
{
    /**
     * Test scheduler:list.
     */
    public function testListCommand(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(ListCommand::class, [])->getDisplay();

        // all
        $this->assertStringContainsString('CommandTestOne', $output);
        $this->assertStringContainsString('CommandTestTwo', $output);
        $this->assertStringContainsString('CommandTestThree', $output);
        $this->assertStringContainsString('CommandTestFour', $output);

        $this->assertStringContainsString('Tags', $output);
        $this->assertStringContainsString('billing, nightly', $output);
    }

    /**
     * One command with an invalid schedule must not break scheduler:list.
     */
    public function testInvalidScheduleIsShown(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->em->getConnection()->executeStatement("UPDATE scheduled_command SET cron_expression = '0 0 30 2 *' WHERE id = 1");

        $output = $this->executeCommand(ListCommand::class)->getDisplay();

        $this->assertStringContainsString('invalid schedule', $output);
        $this->assertStringContainsString('CommandTestFour', $output);
    }

    public function testNeverExecutedCommandHasNoLastExecution(): void
    {
        $this->loadScheduledCommandFixtures();
        $this->assertStringContainsString(' ago', $this->executeCommand(ListCommand::class)->getDisplay());

        $this->em->getConnection()->executeStatement('UPDATE scheduled_command SET last_execution = NULL');
        $this->em->clear();

        $output = $this->executeCommand(ListCommand::class)->getDisplay();
        $this->assertStringContainsString('CommandTestOne', $output);
        $this->assertStringNotContainsString(' ago', $output);
    }
}
