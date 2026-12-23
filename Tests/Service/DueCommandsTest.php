<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\DueCommands;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

class DueCommandsTest extends KernelTestCase
{
    use TypedTestHelpers;

    private const string NOW = '2026-06-15 12:30:00';

    private DueCommands $dueCommands;

    protected function setUp(): void
    {
        self::bootKernel();
        self::databaseTool()->loadFixtures([]);

        $this->dueCommands = new DueCommands(self::service(ScheduledCommandStore::class), new MockClock(self::NOW));
    }

    public function testServiceUsesTheClockOfTheApplication(): void
    {
        $this->assertSame([], self::service(DueCommands::class)->find());
    }

    /**
     * Regression: a command that never ran was scheduled from "now" on every run and never became due.
     */
    public function testNeverExecutedCommandIsDueAfterItsFirstCronMatch(): void
    {
        $command = $this->create('never-executed', '@hourly', createdAt: '2026-06-15 10:00:00');

        $this->assertSame([$command->getId()], $this->dueIds());
    }

    public function testNewCommandIsNotDueBeforeItsFirstCronMatch(): void
    {
        $this->create('new', '0 0 1 1 *', createdAt: self::NOW);

        $this->assertSame([], $this->dueIds());
    }

    public function testInvalidCronExpressionIsSkipped(): void
    {
        $this->create('invalid', 'not a cron', createdAt: '2026-06-13 12:00:00');

        $this->assertSame([], $this->dueIds());
    }

    public function testDisabledAndLockedCommandsAreNotDue(): void
    {
        $this->create('disabled', '@hourly', createdAt: '2026-06-15 10:00:00')->setDisabled(true);
        $this->create('locked', '@hourly', createdAt: '2026-06-15 10:00:00')->setLocked(true);
        self::entityManager()->flush();

        $this->assertSame([], $this->dueIds());
    }

    public function testOrderedByPriority(): void
    {
        $low = $this->create('low', '@hourly', createdAt: '2026-06-15 10:00:00')->setPriority(1);
        $high = $this->create('high', '@hourly', createdAt: '2026-06-15 10:00:00')->setPriority(50);
        self::entityManager()->flush();

        $this->assertSame([$high->getId(), $low->getId()], $this->dueIds());
    }

    private function create(string $name, string $cronExpression, string $createdAt): ScheduledCommandInterface
    {
        $command = self::service(ScheduledCommandFactory::class)->create()
            ->setName($name)
            ->setCommand('cache:clear')
            ->setCronExpression($cronExpression)
            ->setCreatedAt(new \DateTimeImmutable($createdAt));

        self::service(ScheduledCommandStore::class)->save($command);

        return $command;
    }

    /**
     * @return list<int|null>
     */
    private function dueIds(): array
    {
        return array_map(static fn (ScheduledCommandInterface $command): ?int => $command->getId(), $this->dueCommands->find());
    }
}
