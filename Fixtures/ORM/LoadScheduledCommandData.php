<?php

namespace Dukecity\CommandSchedulerBundle\Fixtures\ORM;

use Doctrine\Common\DataFixtures\FixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;

/**
 * @author  Julien Guyon <julienguyon@hotmail.com>
 */
class LoadScheduledCommandData implements FixtureInterface
{
    protected ?ObjectManager $manager = null;

    /**
     * {@inheritdoc}
     */
    public function load(ObjectManager $manager): void
    {
        $this->manager = $manager;

        $today = new \DateTimeImmutable();
        $beforeYesterday = $today->modify('-2 days');

        $this->createScheduledCommand('CommandTestOne', 'debug:event-dispatcher', '--help', '@daily', 'one.log', 100, $beforeYesterday, tags: ['billing', 'nightly']);
        $this->createScheduledCommand('CommandTestTwo', 'debug:event-dispatcher', '', '@daily', 'two.log', 80, $beforeYesterday, true);
        $this->createScheduledCommand('CommandTestThree', 'debug:event-dispatcher', '', '@daily', 'three.log', 60, $today, false, true, tags: ['nightly']);
        $this->createScheduledCommand('CommandTestFour', 'debug:router', '', '@daily', 'four.log', 40, $today, false, false, true, -1);
        $this->createScheduledCommand('CommandTestFive', 'scheduler:test', '0 true', '@daily', 'five.log', 39, $today, false, false, true);
    }

    /**
     * Create a new ScheduledCommand in database.
     *
     * @param list<string> $tags
     */
    protected function createScheduledCommand(
        string $name,
        string $command,
        string $arguments,
        string $cronExpression,
        string $logFile,
        int $priority = 0,
        ?\DateTimeImmutable $lastExecution = null,
        bool $locked = false,
        bool $disabled = false,
        bool $executeNow = false,
        ?int $lastReturnCode = null,
        array $tags = [],
    ): bool {
        if (null === $this->manager) {
            throw new \LogicException('Call load() first.');
        }

        // errors are not swallowed: a fixture that cannot be stored fails the test that loads it
        $scheduledCommand = new ScheduledCommand()
            ->setName($name)
            ->setCommand($command)
            ->setArguments($arguments)
            ->setCronExpression($cronExpression)
            ->setLogFile($logFile)
            ->setPriority($priority)
            ->setLocked($locked)
            ->setDisabled($disabled)
            ->setLastReturnCode($lastReturnCode)
            ->setExecuteImmediately($executeNow)
            ->setTags($tags);

        if (null !== $lastExecution) {
            $scheduledCommand->setLastExecution($lastExecution);
        }

        $this->manager->persist($scheduledCommand);
        $this->manager->flush();

        return true;
    }
}
