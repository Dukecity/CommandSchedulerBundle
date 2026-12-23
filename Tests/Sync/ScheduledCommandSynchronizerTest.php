<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Sync;

use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Sync\ScheduledCommandSynchronizer;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The test application defines "cache-warmup" (option "scheduled_commands"), "app:report" and "weekly-report"
 * (#[AsScheduledCommand] on App\Tests\App\ReportCommand).
 */
class ScheduledCommandSynchronizerTest extends KernelTestCase
{
    use TypedTestHelpers;

    private ScheduledCommandSynchronizer $synchronizer;
    private ScheduledCommandStore $store;

    protected function setUp(): void
    {
        self::bootKernel();
        self::databaseTool()->loadFixtures([]);

        $this->synchronizer = self::service(ScheduledCommandSynchronizer::class);
        $this->store = self::service(ScheduledCommandStore::class);
    }

    public function testDefinitionsOfTheConfigurationAndTheAttributes(): void
    {
        $definitions = [];
        foreach ($this->synchronizer->getDefinitions() as $definition) {
            $definitions[$definition->name] = $definition->command.' '.$definition->arguments;
        }

        $this->assertSame([
            'cache-warmup' => 'cache:warmup ',
            'app:report' => 'app:report --period=daily',
            'weekly-report' => 'app:report --period=weekly',
        ], $definitions);
    }

    public function testCreatesTheDefinedCommands(): void
    {
        $report = $this->synchronizer->sync();

        $this->assertSame(['cache-warmup', 'app:report', 'weekly-report'], $report->created);
        $this->assertTrue($report->hasChanges());

        $warmup = $this->stored('cache-warmup');
        $this->assertSame(['cache:warmup', '*/30 * * * *', 'cache-warmup.log', false, true], [$warmup->getCommand(), $warmup->getCronExpression(), $warmup->getLogFile(), $warmup->isDisabled(), $warmup->isDefinedInCode()]);

        $daily = $this->stored('app:report');
        $this->assertSame([['reports'], 600, true], [$daily->getTags(), $daily->getTimeout(), $daily->isCatchUp()]);

        $weekly = $this->stored('weekly-report');
        $this->assertSame([5, false, true], [$weekly->getPriority(), $weekly->isCatchUp(), $weekly->isDisabled()], 'enabled: false');
        $this->assertSame([2, 600], [$weekly->getRetries(), $weekly->getRetryDelay()]);
    }

    public function testSecondSyncChangesNothing(): void
    {
        $this->synchronizer->sync();
        $this->store->clear();

        $report = $this->synchronizer->sync();

        $this->assertSame(['cache-warmup', 'app:report', 'weekly-report'], $report->unchanged);
        $this->assertFalse($report->hasChanges());
    }

    /**
     * The definition is written back, the state and the fields of the GUI outside the definition are kept.
     */
    public function testChangedDefinitionIsWrittenAndTheStateIsKept(): void
    {
        $this->synchronizer->sync();
        $command = $this->stored('cache-warmup');
        $command->setCronExpression('@daily')->setTags(['edited'])->setDisabled(true)->setNotes('kept')->setLastExecution(new \DateTimeImmutable('2026-01-01 10:00:00'));
        $this->store->flush();
        $this->store->clear();

        $report = $this->synchronizer->sync();

        $this->assertSame(['cache-warmup' => ['cronExpression', 'tags']], $report->updated);
        $command = $this->stored('cache-warmup');
        $this->assertSame(['*/30 * * * *', []], [$command->getCronExpression(), $command->getTags()]);
        $this->assertSame([true, 'kept', '2026-01-01 10:00:00'], [$command->isDisabled(), $command->getNotes(), $command->getLastExecution()?->format('Y-m-d H:i:s')]);
    }

    public function testCommandOfTheGuiWithTheNameOfADefinitionIsTakenOver(): void
    {
        $this->createGuiCommand('cache-warmup', '@hourly');

        $report = $this->synchronizer->sync();

        $this->assertSame(['cache-warmup' => ['command', 'cronExpression', 'logFile', 'definedInCode']], $report->updated);
        $this->assertTrue($this->stored('cache-warmup')->isDefinedInCode());
    }

    public function testCommandsOfTheGuiAreNotTouched(): void
    {
        $this->createGuiCommand('manual', '@hourly');

        $report = $this->synchronizer->sync(prune: true);

        $this->assertSame([], $report->removed);
        $this->assertFalse($this->stored('manual')->isDisabled());
    }

    public function testCommandWhoseDefinitionIsGoneIsDisabledOnce(): void
    {
        $this->createGuiCommand('old-definition', '@hourly')->setDefinedInCode(true);
        $this->store->flush();

        $this->assertSame(['old-definition'], $this->synchronizer->sync()->disabled);
        $this->assertTrue($this->stored('old-definition')->isDisabled());

        $this->assertSame([], $this->synchronizer->sync()->disabled, 'already disabled');
    }

    public function testCommandWhoseDefinitionIsGoneIsRemovedWithPrune(): void
    {
        $this->createGuiCommand('old-definition', '@hourly')->setDefinedInCode(true);
        $this->store->flush();

        $this->assertSame(['old-definition'], $this->synchronizer->sync(prune: true)->removed);
        $this->assertNull($this->store->findByName('old-definition'));
    }

    public function testDryRunChangesNothing(): void
    {
        $this->synchronizer->sync();
        $this->stored('cache-warmup')->setCronExpression('@daily');
        $this->createGuiCommand('stale', '@hourly')->setDefinedInCode(true);
        $this->store->flush();
        $this->store->remove($this->stored('weekly-report'));
        $this->store->clear();

        $report = $this->synchronizer->sync(dryRun: true);
        $pruneReport = $this->synchronizer->sync(dryRun: true, prune: true);
        $this->store->clear();

        $this->assertSame(['weekly-report'], $report->created);
        $this->assertSame(['cache-warmup' => ['cronExpression']], $report->updated);
        $this->assertSame(['stale'], $report->disabled);
        $this->assertSame(['stale'], $pruneReport->removed);

        $this->assertNull($this->store->findByName('weekly-report'));
        $this->assertSame('@daily', $this->stored('cache-warmup')->getCronExpression());
        $this->assertFalse($this->stored('stale')->isDisabled());
    }

    /**
     * An invalid definition is reported and not stored; the others are synced, the invalid changes are never flushed.
     */
    public function testInvalidDefinitionsAreReported(): void
    {
        $this->createGuiCommand('existing', '@hourly')->setDefinedInCode(true);
        $this->store->flush();

        $synchronizer = new ScheduledCommandSynchronizer(
            $this->store,
            self::service(ScheduledCommandFactory::class),
            self::service(ScheduledCommandManager::class),
            [
                ['name' => 'existing', 'command' => 'about', 'cron' => 'not a cron'],
                ['name' => 'new-invalid', 'command' => 'about', 'cron' => 'not a cron'],
                ['name' => 'valid', 'command' => 'about', 'cron' => '@daily'],
            ],
        );

        $dryRun = $synchronizer->sync(dryRun: true);
        $this->assertSame(['new-invalid'], array_keys($dryRun->errors), 'only new commands are validated by a dry run');
        $this->assertSame(['valid'], $dryRun->created);

        $report = $synchronizer->sync();
        $this->store->clear();

        $this->assertSame(['existing', 'new-invalid'], array_keys($report->errors));
        $this->assertStringContainsString('cronExpression', $report->errors['existing'][0]);
        $this->assertSame(['valid'], $report->created);
        $this->assertSame('@hourly', $this->stored('existing')->getCronExpression());
        $this->assertNull($this->store->findByName('new-invalid'));
    }

    private function createGuiCommand(string $name, string $cron): \Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface
    {
        $command = self::service(ScheduledCommandFactory::class)->create()->setName($name)->setCommand('about')->setCronExpression($cron);
        $this->store->save($command);

        return $command;
    }

    private function stored(string $name): \Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface
    {
        $command = $this->store->findByName($name);
        $this->assertNotNull($command, $name);

        return $command;
    }
}
