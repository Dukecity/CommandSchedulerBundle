<?php

namespace Dukecity\CommandSchedulerBundle\Tests\DependencyInjection;

use App\Tests\App\ExitCommand;
use App\Tests\App\ReportCommand;
use Dukecity\CommandSchedulerBundle\Attribute\AsScheduledCommand;
use Dukecity\CommandSchedulerBundle\DependencyInjection\Compiler\ScheduledCommandDefinitionPass;
use Dukecity\CommandSchedulerBundle\Sync\ScheduledCommandSynchronizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

class ScheduledCommandDefinitionPassTest extends TestCase
{
    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(ScheduledCommandSynchronizer::class, ScheduledCommandSynchronizer::class)->setArguments([null, null, null, []]);

        return $container;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function definitions(ContainerBuilder $container): array
    {
        new ScheduledCommandDefinitionPass()->process($container);

        /** @var list<array<string, mixed>> $definitions */
        $definitions = $container->getDefinition(ScheduledCommandSynchronizer::class)->getArgument(3);

        return $definitions;
    }

    public function testWithoutTheSynchronizerNothingHappens(): void
    {
        $container = new ContainerBuilder();
        new ScheduledCommandDefinitionPass()->process($container);

        $this->assertFalse($container->hasDefinition(ScheduledCommandSynchronizer::class));
    }

    public function testConfigurationAndAttributes(): void
    {
        $container = $this->container();
        $container->setParameter(ScheduledCommandDefinitionPass::PARAMETER, ['nightly' => ['command' => 'app:nightly', 'cron' => '@daily']]);
        $container->register('report', ReportCommand::class)
            ->addTag('console.command', ['command' => 'app:report|app:rep'])
            ->addTag(ScheduledCommandDefinitionPass::TAG, new AsScheduledCommand(cron: '@hourly')->toTagAttributes())
            ->addTag(ScheduledCommandDefinitionPass::TAG, new AsScheduledCommand(cron: '@weekly', name: 'weekly')->toTagAttributes());

        $definitions = $this->definitions($container);

        $this->assertSame(['nightly', 'app:report', 'weekly'], array_column($definitions, 'name'));
        $this->assertSame(['app:nightly', 'app:report', 'app:report'], array_column($definitions, 'command'));
        $this->assertSame('@weekly', $definitions[2]['cron']);
    }

    /**
     * Without a "command" in the "console.command" tag: the #[AsCommand] of the class. A hidden command has a leading "|".
     */
    public function testCommandNameFromTheAsCommandAttribute(): void
    {
        $container = $this->container();
        $container->register('report', ReportCommand::class)
            ->addTag('console.command')
            ->addTag(ScheduledCommandDefinitionPass::TAG, new AsScheduledCommand(cron: '@hourly')->toTagAttributes());
        $container->register('hidden', ExitCommand::class)
            ->addTag('console.command', ['command' => '|app:hidden'])
            ->addTag(ScheduledCommandDefinitionPass::TAG, new AsScheduledCommand(cron: '@hourly')->toTagAttributes());

        $this->assertSame(['app:report', 'app:hidden'], array_column($this->definitions($container), 'name'));
    }

    public function testDuplicateNameIsRefused(): void
    {
        $container = $this->container();
        $container->setParameter(ScheduledCommandDefinitionPass::PARAMETER, ['app:report' => ['command' => 'app:report', 'cron' => '@daily']]);
        $container->register('report', ReportCommand::class)
            ->addTag(ScheduledCommandDefinitionPass::TAG, new AsScheduledCommand(cron: '@hourly')->toTagAttributes());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The scheduled command "app:report" is defined twice');

        $this->definitions($container);
    }

    public function testClassWithoutAsCommandIsRefused(): void
    {
        $container = $this->container();
        $container->register('not-a-command', \stdClass::class)
            ->addTag(ScheduledCommandDefinitionPass::TAG, new AsScheduledCommand(cron: '@hourly')->toTagAttributes());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('#[AsScheduledCommand] on "not-a-command" needs a console command with #[AsCommand].');

        $this->definitions($container);
    }

    public function testEmptyCommandNameIsRefused(): void
    {
        $container = $this->container();
        $container->register('report', ReportCommand::class)
            ->addTag('console.command', ['command' => '|'])
            ->addTag(ScheduledCommandDefinitionPass::TAG, new AsScheduledCommand(cron: '@hourly')->toTagAttributes());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid console command name "|".');

        $this->definitions($container);
    }
}
