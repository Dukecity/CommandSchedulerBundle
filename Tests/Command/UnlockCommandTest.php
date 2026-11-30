<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Doctrine\Persistence\Mapping\MappingException;
use Dukecity\CommandSchedulerBundle\Command\UnlockCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;

/**
 * Class UnlockCommandTest.
 */
class UnlockCommandTest extends AbstractCommandTest
{
    /**
     * Test scheduler:unlock without --all option.
     */
    public function testUnlockAll(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // One command is locked in fixture (2), another have a -1 return code as lastReturn (4)
        $output = $this->executeCommand(UnlockCommand::class, ['--all' => true])->getDisplay();

        $this->assertStringContainsString('CommandTestTwo', $output);
        $this->assertStringNotContainsString('CommandTestOne', $output);
        $this->assertStringNotContainsString('CommandTestThree', $output);

        try {
            $this->em->clear();
        } catch (MappingException $e) {
            echo 'Error with Mapping '.$e->getMessage();
        }
        $two = $this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'CommandTestTwo']);

        $this->assertFalse($two->isLocked());
    }

    /**
     * Test scheduler:unlock with given command name.
     */
    public function testUnlockByName(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // One command is locked in fixture (2), another have a -1 return code as lastReturn (4)
        $output = $this->executeCommand(UnlockCommand::class, ['name' => 'CommandTestTwo'])->getDisplay();

        $this->assertStringContainsString('CommandTestTwo', $output);

        try {
            $this->em->clear();
        } catch (MappingException $e) {
            echo 'Error with Mapping '.$e->getMessage();
        }
        $two = $this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'CommandTestTwo']);

        $this->assertFalse($two->isLocked());
    }

    /**
     * Test scheduler:unlock with given command name and timeout.
     */
    public function testUnlockByNameWithTimout(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // One command is locked in fixture with last execution two days ago (2),
        // another have a -1 return code as lastReturn (4)
        $output = $this->executeCommand(
            UnlockCommand::class,
            ['name' => 'CommandTestTwo', '--lock-timeout' => 3 * 24 * 60 * 60]
        )
            ->getDisplay();

        $this->assertStringContainsString('Skipping', $output);
        $this->assertStringContainsString('CommandTestTwo', $output);

        try {
            $this->em->clear();
        } catch (MappingException $e) {
            echo 'Error with Mapping '.$e->getMessage();
        }
        $two = $this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'CommandTestTwo']);

        $this->assertTrue($two->isLocked());
    }

    public function testUnlockWithoutNameOrAllFails(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(UnlockCommand::class, [], [], 1)->getDisplay());

        $this->assertStringContainsString('Either the name of a scheduled command or the --all option must be set.', $output);
    }

    public function testUnlockUnknownOrDisabledNameFails(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(UnlockCommand::class, ['name' => 'does-not-exist'], [], 1)->getDisplay());
        $this->assertStringContainsString('Scheduled Command with name "does-not-exist" not found or is disabled.', $output);

        // fixture 3 is disabled
        $output = $this->normalize($this->executeCommand(UnlockCommand::class, ['name' => 'CommandTestThree'], [], 1)->getDisplay());
        $this->assertStringContainsString('not found or is disabled', $output);
    }

    public function testUnlockNotLockedCommandIsSkipped(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->normalize($this->executeCommand(UnlockCommand::class, ['name' => 'CommandTestOne'])->getDisplay());

        $this->assertStringContainsString('Skipping: Scheduled Command "CommandTestOne" is not locked.', $output);
    }

    /**
     * Without --lock-timeout the configured "lock_timeout" (300 seconds in the test app) is used,
     * not the hard coded default of one hour.
     */
    public function testUnlockUsesConfiguredLockTimeout(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        $two = $this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'CommandTestTwo']);
        $two->setLastExecution(new \DateTimeImmutable('-10 minutes'));
        $this->em->flush();

        $output = $this->executeCommand(UnlockCommand::class, ['name' => 'CommandTestTwo'])->getDisplay();

        $this->assertStringNotContainsString('Skipping', $output);
        $this->em->clear();
        $two = $this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'CommandTestTwo']);
        $this->assertFalse($two->isLocked());
    }
}
