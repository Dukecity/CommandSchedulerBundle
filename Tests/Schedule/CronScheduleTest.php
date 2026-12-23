<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Schedule;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CronScheduleTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 12:30:20');
    }

    private function command(
        string $cron = '0 * * * *',
        ?string $createdAt = '2026-06-15 12:10:00',
        ?string $lastExecution = null,
    ): ScheduledCommand {
        $command = new ScheduledCommand();
        $command->setName('test')->setCommand('cache:clear')->setCronExpression($cron);

        // the constructor sets createdAt to the real time: use a fixed one (or none, like rows created before the column existed)
        $reflection = new \ReflectionProperty(ScheduledCommand::class, 'createdAt');
        $reflection->setValue($command, null === $createdAt ? null : new \DateTimeImmutable($createdAt));

        if (null !== $lastExecution) {
            $command->setLastExecution(new \DateTimeImmutable($lastExecution));
        }

        return $command;
    }

    public function testScheduledRunDateIsAnchoredOnLastExecution(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 09:00:05');

        $this->assertEquals(new \DateTimeImmutable('2026-06-15 10:00:00'), CronSchedule::getScheduledRunDate($command));
    }

    public function testScheduledRunDateOfANeverExecutedCommandIsAnchoredOnCreation(): void
    {
        $command = $this->command(createdAt: '2026-06-15 12:10:00');

        $this->assertEquals(new \DateTimeImmutable('2026-06-15 13:00:00'), CronSchedule::getScheduledRunDate($command));
    }

    public function testScheduledRunDateWithoutAnyAnchorIsNull(): void
    {
        $this->assertNull(CronSchedule::getScheduledRunDate($this->command(createdAt: null)));
    }

    public function testNewCommandIsNotDueBeforeItsFirstCronMatch(): void
    {
        $command = $this->command(createdAt: '2026-06-15 12:10:00');

        $this->assertFalse(CronSchedule::isDue($command, $this->now));
        $this->assertFalse(CronSchedule::isDue($command, new \DateTimeImmutable('2026-06-15 12:59:59')));
    }

    /**
     * Regression: a command that never ran used to be scheduled from "now" on every scheduler:execute,
     * so its next run was always in the future and it never ran.
     */
    public function testNewCommandIsDueAtItsFirstCronMatch(): void
    {
        $command = $this->command(createdAt: '2026-06-15 12:10:00');

        $this->assertTrue(CronSchedule::isDue($command, new \DateTimeImmutable('2026-06-15 13:00:00')));
        $this->assertTrue(CronSchedule::isDue($command, new \DateTimeImmutable('2026-06-15 13:00:01')));
    }

    public function testCommandWithoutAnyAnchorIsDue(): void
    {
        $this->assertTrue(CronSchedule::isDue($this->command(createdAt: null), $this->now));
    }

    public function testOverdueCommandIsDue(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 09:00:05');

        $this->assertTrue(CronSchedule::isDue($command, $this->now));
    }

    public function testCommandThatJustRanIsNotDue(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 12:00:02');

        $this->assertFalse(CronSchedule::isDue($command, $this->now));
    }

    public function testPendingRetryIsDueAtItsTime(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 12:00:02');

        $command->setRetryAt(new \DateTimeImmutable('2026-06-15 12:31:00'));
        $this->assertFalse(CronSchedule::isDue($command, $this->now));
        $this->assertEquals(new \DateTimeImmutable('2026-06-15 12:31:00'), CronSchedule::getNextRunDate($command, $this->now));

        $command->setRetryAt(new \DateTimeImmutable('2026-06-15 12:30:00'));
        $this->assertTrue(CronSchedule::isDue($command, $this->now));
        $this->assertEquals($this->now, CronSchedule::getNextRunDate($command, $this->now));

        // the next cron match comes first
        $command->setRetryAt(new \DateTimeImmutable('2026-06-15 14:00:00'));
        $this->assertEquals(new \DateTimeImmutable('2026-06-15 13:00:00'), CronSchedule::getNextRunDate($command, $this->now));

        $command->setDisabled(true)->setRetryAt(new \DateTimeImmutable('2026-06-15 12:00:00'));
        $this->assertFalse(CronSchedule::isDue($command, $this->now), 'a disabled command is not retried');
    }

    public function testPendingRetryOfACommandWithoutAnchor(): void
    {
        $command = $this->command(createdAt: null)->setRetryAt(new \DateTimeImmutable('2026-06-15 13:00:00'));

        $this->assertEquals(new \DateTimeImmutable('2026-06-15 13:00:00'), CronSchedule::getNextRunDate($command, $this->now));
    }

    public function testExecuteImmediatelyIsDue(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 12:00:02')->setExecuteImmediately(true);

        $this->assertTrue(CronSchedule::isDue($command, $this->now));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function disabledOrLockedProvider(): iterable
    {
        yield 'disabled' => [true, false];
        yield 'locked' => [false, true];
    }

    #[DataProvider('disabledOrLockedProvider')]
    public function testDisabledOrLockedCommandIsNeitherDueNorScheduled(bool $disabled, bool $locked): void
    {
        $command = $this->command(lastExecution: '2026-06-15 09:00:05')
            ->setExecuteImmediately(true)
            ->setDisabled($disabled)
            ->setLocked($locked);

        $this->assertFalse(CronSchedule::isDue($command, $this->now));
        $this->assertNull(CronSchedule::getNextRunDate($command, $this->now));
    }

    public function testNextRunDateIsTheScheduledRunDate(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 12:00:02');

        $this->assertEquals(new \DateTimeImmutable('2026-06-15 13:00:00'), CronSchedule::getNextRunDate($command, $this->now));
    }

    /**
     * The display used to compute the next run from "now", while the scheduler computed it from the last execution:
     * an overdue command showed a future date although it runs on the next scheduler:execute.
     */
    public function testNextRunDateOfAnOverdueCommandIsNow(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 09:00:05');

        $this->assertEquals($this->now, CronSchedule::getNextRunDate($command, $this->now));
    }

    public function testNextRunDateWithoutAnyAnchorIsNow(): void
    {
        $this->assertEquals($this->now, CronSchedule::getNextRunDate($this->command(createdAt: null), $this->now));
    }

    public function testNextRunDateWithExecuteImmediately(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 12:00:02')->setExecuteImmediately(true);

        $this->assertEquals($this->now, CronSchedule::getNextRunDate($command, $this->now));
        $this->assertEquals(
            new \DateTimeImmutable('2026-06-15 13:00:00'),
            CronSchedule::getNextRunDate($command, $this->now, checkExecuteImmediately: false)
        );
    }

    public function testNextRunDateAcceptsAMutableNow(): void
    {
        $command = $this->command(lastExecution: '2026-06-15 09:00:05');

        $this->assertEquals($this->now, CronSchedule::getNextRunDate($command, \DateTime::createFromImmutable($this->now)));
    }

    public function testInvalidCronExpressionThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CronSchedule::isDue($this->command(cron: 'not a cron'), $this->now);
    }

    /**
     * An expression that is valid but never matches (February 30th) is rejected with or without an anchor: found by
     * mutation testing, nothing covered the check for a command that has neither run nor a creation date.
     */
    #[DataProvider('neverMatchingAnchors')]
    public function testCronExpressionThatNeverMatchesThrows(?string $createdAt): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The cron expression "0 0 30 2 *" never matches a date.');

        CronSchedule::getScheduledRunDate($this->command(cron: '0 0 30 2 *', createdAt: $createdAt), $this->now);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function neverMatchingAnchors(): iterable
    {
        yield 'created' => ['2026-06-15 12:10:00'];
        yield 'no anchor' => [null];
    }

    public function testDisplayAndSchedulerAgree(): void
    {
        foreach (['2026-06-15 09:00:05', '2026-06-15 12:00:02', '2026-06-14 23:59:59'] as $lastExecution) {
            $command = $this->command(lastExecution: $lastExecution);
            $nextRunDate = CronSchedule::getNextRunDate($command, $this->now);

            $this->assertNotNull($nextRunDate);
            $this->assertSame(
                CronSchedule::isDue($command, $this->now),
                $nextRunDate <= $this->now,
                'last execution '.$lastExecution
            );
        }
    }

    /**
     * A command that does not catch up: a run missed while the command was still running (or the scheduler was down)
     * is skipped, the command runs at its next cron match.
     */
    public function testMissedRunIsSkippedWithoutCatchUp(): void
    {
        // started at 10:00, its 11:00 and 12:00 runs were missed (e.g. it ran until 12:15): now is 12:30
        $command = $this->command(lastExecution: '2026-06-15 10:00:02')->setCatchUp(false);

        $this->assertFalse(CronSchedule::isDue($command, $this->now));
        $this->assertEquals(new \DateTimeImmutable('2026-06-15 13:00:00'), CronSchedule::getNextRunDate($command, $this->now));

        // with catch-up (default) it runs once right away
        $this->assertTrue(CronSchedule::isDue($command->setCatchUp(true), $this->now));
    }

    /**
     * Without catch-up the command still runs during the minute of its cron match, even if the scheduler checks it a
     * few seconds late.
     */
    #[DataProvider('provideMinuteOfTheMatch')]
    public function testRunsInTheMinuteOfItsMatchWithoutCatchUp(string $now, bool $due): void
    {
        $command = $this->command(lastExecution: '2026-06-15 11:00:01')->setCatchUp(false);

        $this->assertSame($due, CronSchedule::isDue($command, new \DateTimeImmutable($now)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideMinuteOfTheMatch(): iterable
    {
        yield 'just before' => ['2026-06-15 11:59:59', false];
        yield 'at the match' => ['2026-06-15 12:00:00', true];
        yield 'late in the minute' => ['2026-06-15 12:00:59', true];
        yield 'the next minute' => ['2026-06-15 12:01:00', false];
    }

    public function testNeverExecutedCommandWithoutCatchUpWaitsForItsNextMatch(): void
    {
        $command = $this->command(createdAt: '2026-06-15 10:10:00')->setCatchUp(false);

        $this->assertFalse(CronSchedule::isDue($command, $this->now));
        $this->assertTrue(CronSchedule::isDue($command, new \DateTimeImmutable('2026-06-15 13:00:10')));
    }
}
