<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\SyncCommand;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Sync\ScheduledCommandSynchronizer;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SyncCommandTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    public function testSync(): void
    {
        $this->databaseTool->loadFixtures([]);

        $output = $this->normalize($this->executeCommand(SyncCommand::class)->getDisplay());
        $this->assertStringContainsString('cache-warmup created', $output);
        $this->assertStringContainsString('weekly-report created', $output);
        $this->assertStringContainsString('3 defined in code, 0 unchanged.', $output);

        $output = $this->normalize($this->executeCommand(SyncCommand::class)->getDisplay());
        $this->assertStringNotContainsString('created', $output);
        $this->assertStringContainsString('3 defined in code, 3 unchanged.', $output);
    }

    public function testDryRunUpdatesDisabledAndRemoved(): void
    {
        $this->databaseTool->loadFixtures([]);
        $this->executeCommand(SyncCommand::class);
        $store = self::service(ScheduledCommandStore::class);
        $store->findByName('cache-warmup')?->setPriority(9);
        $store->save(self::service(ScheduledCommandFactory::class)->create()->setName('stale')->setCommand('about')->setCronExpression('@daily')->setDefinedInCode(true));
        $store->clear();

        $output = $this->normalize($this->executeCommand(SyncCommand::class, ['--dry-run' => true])->getDisplay());
        $this->assertStringContainsString('Would be', $output);
        $this->assertStringContainsString('cache-warmup updated priority', $output);
        $this->assertStringContainsString('stale disabled no longer defined', $output);
        $this->assertStringContainsString('Dry run, nothing was changed.', $output);

        $output = $this->normalize($this->executeCommand(SyncCommand::class, ['--prune' => true])->getDisplay());
        $this->assertStringContainsString('stale removed no longer defined', $output);
        $this->assertStringNotContainsString('Dry run', $output);
    }

    public function testInvalidDefinitionFails(): void
    {
        $this->databaseTool->loadFixtures([]);
        $command = new SyncCommand(new ScheduledCommandSynchronizer(
            self::service(ScheduledCommandStore::class),
            self::service(ScheduledCommandFactory::class),
            self::service(ScheduledCommandManager::class),
            [['name' => 'broken', 'command' => 'about', 'cron' => 'not a cron']],
        ));

        $tester = new CommandTester($command);
        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $output = $this->normalize($tester->getDisplay());
        $this->assertStringContainsString('broken invalid cronExpression', $output);
        $this->assertStringContainsString('Invalid definitions were not stored.', $output);
    }
}
