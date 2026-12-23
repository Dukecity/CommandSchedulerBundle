<?php

namespace Dukecity\CommandSchedulerBundle\Sync;

use Dukecity\CommandSchedulerBundle\Exception\InvalidScheduledCommandException;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;

/**
 * Brings the stored scheduled commands in line with the ones defined in code (#[AsScheduledCommand], option
 * "scheduled_commands"), see scheduler:sync:
 *
 * - a missing command is created (validated like the GUI)
 * - a changed definition is written into the stored command; its state (enabled, last execution, lock) is kept
 * - a command with the same name created in the GUI is taken over: from then on the code defines it
 * - a command whose definition is gone is disabled, or removed with $prune
 *
 * Commands created in the GUI or with scheduler:add (not "defined in code") are never touched otherwise.
 */
final class ScheduledCommandSynchronizer
{
    /** @var list<ScheduledCommandDefinition> */
    private array $definitions;

    /**
     * @param list<array{name: string, command: string, cron: string, arguments?: string, priority?: int, log_file?: string|null, tags?: list<string>, timeout?: int|null, catch_up?: bool, enabled?: bool, retries?: int, retry_delay?: int}> $definitions
     *                                                                                                                                                                                                                                                      collected by ScheduledCommandDefinitionPass
     */
    public function __construct(
        private readonly ScheduledCommandStore $store,
        private readonly ScheduledCommandFactory $factory,
        private readonly ScheduledCommandManager $manager,
        array $definitions = [],
    ) {
        $this->definitions = array_map(ScheduledCommandDefinition::fromArray(...), $definitions);
    }

    /**
     * @return list<ScheduledCommandDefinition>
     */
    public function getDefinitions(): array
    {
        return $this->definitions;
    }

    /**
     * @param bool $dryRun only report what would change
     * @param bool $prune  remove the commands whose definition is gone, instead of disabling them
     */
    public function sync(bool $dryRun = false, bool $prune = false): SyncReport
    {
        $report = new SyncReport();
        $names = [];

        foreach ($this->definitions as $definition) {
            $names[] = $definition->name;
            $this->syncDefinition($definition, $dryRun, $report);
        }

        foreach ($this->store->findAll() as $command) {
            if (!$command->isDefinedInCode() || in_array($command->getName(), $names, true)) {
                continue;
            }

            if ($prune) {
                $report->removed[] = $command->getName();
                if (!$dryRun) {
                    $this->store->remove($command);
                }
            } elseif (!$command->isDisabled()) {
                $report->disabled[] = $command->getName();
                if (!$dryRun) {
                    $command->setDisabled(true);
                    $this->store->flush();
                }
            }
        }

        return $report;
    }

    private function syncDefinition(ScheduledCommandDefinition $definition, bool $dryRun, SyncReport $report): void
    {
        $command = $this->store->findByName($definition->name);

        if (null === $command) {
            $command = $this->factory->create();
            $definition->applyTo($command);

            if ($dryRun) {
                $violations = $this->manager->validate($command);
                if (count($violations) > 0) {
                    $report->errors[$definition->name] = InvalidScheduledCommandException::messages($violations);
                } else {
                    $report->created[] = $definition->name;
                }

                return;
            }

            try {
                $this->manager->create($command);
                $report->created[] = $definition->name;
            } catch (InvalidScheduledCommandException $e) {
                $report->errors[$definition->name] = InvalidScheduledCommandException::messages($e->getViolations());
            }

            return;
        }

        $changes = $definition->changes($command);

        if ([] === $changes) {
            $report->unchanged[] = $definition->name;

            return;
        }

        if ($dryRun) {
            $report->updated[$definition->name] = $changes;

            return;
        }

        $definition->applyTo($command);

        try {
            $this->manager->update($command);
            $report->updated[$definition->name] = $changes;
        } catch (InvalidScheduledCommandException $e) {
            $report->errors[$definition->name] = InvalidScheduledCommandException::messages($e->getViolations());
            // the invalid changes must not be flushed with the next command
            $this->store->clear();
        }
    }
}
