<?php /** @noinspection ALL */

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\ExecuteCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Liip\TestFixturesBundle\Test\FixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Class ExecuteCommandTest.
 */
class ExecuteCommandTest extends AbstractCommandTest
{
    /**
     * Test scheduler:execute without option.
     */
    public function testExecute()
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();

        $this->assertStringContainsString('Start : Execute', $output);
        $this->assertStringContainsString('CommandTestOne: debug:container', $output);
        $this->assertStringContainsString('CommandTestFour: debug:router', $output);

        # the second call should show that no commands needs exceution
        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();
        $this->assertStringContainsString('Nothing to do', $output);
    }

    /**
     * Test scheduler:execute without option.
     */
    public function testExecuteWithNoOutput()
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(ExecuteCommand::class, ['--no-output' => true])->getDisplay();

        $this->assertEquals('', $output);

        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();
        $this->assertStringContainsString('Nothing to do', $output);
    }

    /**
     * Test scheduler:execute with --dump option.
     */
    public function testExecuteWithDump()
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(ExecuteCommand::class, ['--dump' => true])->getDisplay();

        $this->assertStringContainsString('Start : Dump', $output);
        $this->assertStringContainsString('CommandTestOne:', $output);
        $this->assertStringContainsString('CommandTestFour:', $output);
    }

    /**
     * A command locked by another process after scheduler:execute selected it is reported as skipped.
     */
    public function testCommandLockedDuringRunIsSkipped(): void
    {
        $this->loadScheduledCommandFixtures();

        // when the first command starts, another scheduler locks "CommandTestFour" (id 4)
        $connection = $this->em->getConnection();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(SchedulerCommandPreExecutionEvent::class, static function () use ($connection): void {
            $connection->executeStatement('UPDATE scheduled_command SET locked = 1 WHERE id = 4');
        });

        $output = $this->executeCommand(ExecuteCommand::class)->getDisplay();

        $this->assertStringContainsString('CommandTestFour: SKIPPED (locked by another process)', $output);
        $this->assertStringContainsString('CommandTestOne: debug:container', $output);

        $this->em->clear();
        $this->assertTrue($this->em->find(ScheduledCommand::class, 4)->isLocked(), 'lock of the other process is kept');
    }
}
