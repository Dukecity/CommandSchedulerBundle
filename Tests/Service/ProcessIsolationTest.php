<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use App\Tests\App\ExecutionEventRecorder;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ExecutionStatus;
use Dukecity\CommandSchedulerBundle\Service\ProcessCommandRunner;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Option "process_isolation": every scheduled command runs in its own PHP process.
 */
class ProcessIsolationTest extends KernelTestCase
{
    use TypedTestHelpers;

    private ScheduledCommandStore $store;
    private ExecutionEventRecorder $recorder;

    protected function setUp(): void
    {
        self::bootKernel();
        self::service(DatabaseToolCollection::class)->get()->loadFixtures([]);

        $this->store = self::service(ScheduledCommandStore::class);
        $this->recorder = self::service(ExecutionEventRecorder::class);
    }

    /**
     * exit() in process would end the scheduler (and this test run): isolated, it is a failed execution.
     */
    public function testExitOfTheCommandDoesNotStopTheScheduler(): void
    {
        $command = $this->createCommand('exit', 'app:exit', '7');

        $result = $this->executor()->execute($command, 'test');

        $this->assertSame(ExecutionStatus::Failed, $result->status);
        $this->assertSame(7, $result->getReturnCode());
        $this->assertCommandState('exit', 7);
    }

    /**
     * The output of the child process goes into the execution history as well.
     */
    public function testOutputIsRecordedInTheHistory(): void
    {
        $command = $this->createCommand('exit', 'app:exit', '3');
        $history = self::service(ExecutionHistory::class);

        $this->executor(history: $history)->execute($command, 'test');

        $this->assertSame('exiting with 3', $history->findLatest($command->getId())[0]->getOutput());
    }

    public function testSuccessfulCommand(): void
    {
        $command = $this->createCommand('ok', 'scheduler:test', '0');

        $executor = $this->executor();
        $this->assertTrue($executor->isProcessIsolated());
        $result = $executor->execute($command, 'test');

        $this->assertTrue($result->isSuccessful());
        $this->assertCommandState('ok', 0);
    }

    /**
     * A command running longer than "process_timeout" is stopped and fails, its lock is released.
     */
    public function testTimeout(): void
    {
        $command = $this->createCommand('slow', 'scheduler:test', '10');

        $start = microtime(true);
        $result = $this->executor(timeout: 1)->execute($command, 'test');

        $this->assertLessThan(8, microtime(true) - $start);
        $this->assertSame(ExecutionStatus::Error, $result->status);
        $this->assertInstanceOf(ProcessTimedOutException::class, $result->exception);
        $this->assertCommandState('slow', CommandSchedulerExecution::RESULT_ERROR);
    }

    /**
     * The policy and the arguments are checked in the scheduler: no process is started for invalid commands.
     */
    public function testNotAllowedCommandIsNotStarted(): void
    {
        $command = $this->createCommand('excluded', 'app:exit', '0');
        $policy = new CommandPolicy(excludedCommands: ['app:exit']);

        $result = $this->executor(policy: $policy)->execute($command, 'test');

        $this->assertSame(ExecutionStatus::NotAllowed, $result->status);
    }

    public function testPostExecutionEventIsDispatched(): void
    {
        $command = $this->createCommand('event', 'app:exit', '2');

        $this->executor()->execute($command, 'test');

        $event = end($this->recorder->events);
        $this->assertInstanceOf(SchedulerCommandPostExecutionEvent::class, $event);
        $this->assertSame(2, $event->getResult());
        $this->assertNotNull($event->getRuntime());
    }

    private function executor(?int $timeout = null, ?CommandPolicy $policy = null, ?ExecutionHistory $history = null): CommandSchedulerExecution
    {
        return new CommandSchedulerExecution(
            self::bootedKernel(),
            '',
            null,
            self::service(EventDispatcherInterface::class, 'event_dispatcher'),
            self::service(ManagerRegistry::class, 'doctrine'),
            'default',
            $this->store,
            self::service(ScheduledCommandLocker::class),
            $policy ?? new CommandPolicy(),
            new ProcessCommandRunner(__DIR__.'/../App/process-console', $timeout),
            $history,
        );
    }

    private function createCommand(string $name, string $command, string $arguments): ScheduledCommand
    {
        $scheduledCommand = new ScheduledCommand()
            ->setName($name)
            ->setCommand($command)
            ->setArguments($arguments)
            ->setCronExpression('@daily');
        $this->store->save($scheduledCommand);

        return $scheduledCommand;
    }

    private function assertCommandState(string $name, int $lastReturnCode): void
    {
        $this->store->clear();
        $command = $this->store->findByName($name);
        $this->assertNotNull($command);
        $this->assertSame($lastReturnCode, $command->getLastReturnCode());
        $this->assertFalse($command->isLocked());
    }

    /**
     * The timeout of the scheduled command wins over "process_timeout".
     */
    public function testTimeoutOfTheCommandWinsOverTheOption(): void
    {
        $command = $this->createCommand('slow-own-timeout', 'scheduler:test', '10');
        $command->setTimeout(1);
        $this->store->flush();

        $start = microtime(true);
        $result = $this->executor(timeout: 3600)->execute($command, 'test');

        $this->assertLessThan(8, microtime(true) - $start);
        $this->assertInstanceOf(ProcessTimedOutException::class, $result->exception);
        $this->assertCommandState('slow-own-timeout', CommandSchedulerExecution::RESULT_ERROR);
    }
}
