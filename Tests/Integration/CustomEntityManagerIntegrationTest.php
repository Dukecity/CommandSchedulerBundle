<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Integration;

use App\Tests\App\AppKernelCustomManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Dukecity\CommandSchedulerBundle\Command\AddCommand;
use Dukecity\CommandSchedulerBundle\Command\DisableCommand;
use Dukecity\CommandSchedulerBundle\Command\ExecuteCommand;
use Dukecity\CommandSchedulerBundle\Command\ListCommand;
use Dukecity\CommandSchedulerBundle\Command\MonitorCommand;
use Dukecity\CommandSchedulerBundle\Command\RemoveCommand;
use Dukecity\CommandSchedulerBundle\Command\UnlockCommand;
use Dukecity\CommandSchedulerBundle\Entity\History\ScheduledCommandExecution;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Integration tests for a non-default entity manager configured via "doctrine_manager".
 *
 * The scheduler entity lives only in the "scheduler" entity manager (own SQLite database);
 * the "default" entity manager has no mapping and no table for it. Every part of the bundle
 * (controllers, commands, services, subscriber) must therefore use the "scheduler" manager.
 */
class CustomEntityManagerIntegrationTest extends WebTestCase
{
    use TypedTestHelpers;

    private const MANAGER = 'scheduler';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected static function getKernelClass(): string
    {
        return AppKernelCustomManager::class;
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects();

        $this->em = self::entityManager(self::MANAGER);

        new SchemaTool($this->em)->updateSchema($this->em->getMetadataFactory()->getAllMetadata());

        self::service(DatabaseToolCollection::class)
            ->get(self::MANAGER)
            ->loadFixtures([LoadScheduledCommandData::class]);
    }

    private function findStored(string $name): ?ScheduledCommand
    {
        $this->em->clear();

        return $this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => $name]);
    }

    private function stored(string $name): ScheduledCommand
    {
        $this->em->clear();

        return self::findCommandByName($name, $this->em);
    }

    /**
     * @param class-string<Command> $commandClass
     * @param array<string, mixed>  $arguments
     */
    private function executeCommand(string $commandClass, array $arguments = [], int $expectedExitCode = Command::SUCCESS): CommandTester
    {
        $cmd = self::service($commandClass);
        $cmd->setApplication(new Application(self::bootedKernel()));

        $tester = new CommandTester($cmd);
        $result = $tester->execute($arguments, ['capture_stderr_separately' => true]);

        $this->assertSame($expectedExitCode, $result, $tester->getDisplay());

        return $tester;
    }

    public function testDoctrineManagerParameterIsConfigured(): void
    {
        $this->assertSame(
            self::MANAGER,
            $this->client->getContainer()->getParameter('dukecity_command_scheduler.doctrine_manager')
        );
    }

    public function testEntityIsMappedOnConfiguredManagerOnly(): void
    {
        $doctrine = self::service(ManagerRegistry::class, 'doctrine');

        $this->assertSame($this->em, $doctrine->getManagerForClass(ScheduledCommand::class));
        $this->assertTrue(
            $doctrine->getManager('default')->getMetadataFactory()->isTransient(ScheduledCommand::class),
            'The scheduler entity must not be mapped on the default entity manager'
        );
        $connection = $doctrine->getConnection('default');
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertFalse(
            $connection->createSchemaManager()->tablesExist(['scheduled_command']),
            'The default connection must not contain the scheduler table'
        );
        $this->assertCount(5, $this->em->getRepository(ScheduledCommand::class)->findAll());
    }

    /**
     * "execution_history" is disabled: the bundle mapping leaves out the history entity (no table in migrations).
     */
    public function testHistoryEntityIsNotMappedWhenDisabled(): void
    {
        $mappedClasses = array_map(
            static fn ($metadata): string => $metadata->getName(),
            $this->em->getMetadataFactory()->getAllMetadata()
        );

        $this->assertContains(ScheduledCommand::class, $mappedClasses);
        $this->assertNotContains(ScheduledCommandExecution::class, $mappedClasses);
        $this->assertFalse(self::getContainer()->has(ExecutionHistory::class));
    }

    public function testQueryServiceUsesConfiguredManager(): void
    {
        $queryService = self::service(ScheduledCommandStore::class);

        $this->assertCount(1, $queryService->findLockedCommand());
        $this->assertNotEmpty($queryService->findEnabledCommand());
        $this->assertSame('CommandTestFour', $queryService->findFailedCommand()[0]->getName());
    }

    public function testListControllerShowsCommands(): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/list');

        $this->assertResponseIsSuccessful();
        $this->assertCount(5, $crawler->filter('form[action^="/command-scheduler/action/toggle/"]'));
    }

    public function testListControllerToggle(): void
    {
        $id = $this->stored('CommandTestOne')->getId();

        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $form = $crawler->filter(sprintf('form[action="/command-scheduler/action/toggle/%d"]', $id))->form();
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->stored('CommandTestOne')->isDisabled());
    }

    public function testDetailControllerCreatesCommand(): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('command_scheduler_detail_save')->form();
        $form->setValues([
            'command_scheduler_detail[name]' => 'custom-manager-create',
            'command_scheduler_detail[command]' => 'about',
            'command_scheduler_detail[arguments]' => '',
            'command_scheduler_detail[cronExpression]' => '@daily',
            'command_scheduler_detail[logFile]' => '',
            'command_scheduler_detail[priority]' => '0',
        ]);
        $crawler = $this->client->submit($form);

        $this->assertCount(6, $crawler->filter('form[action^="/command-scheduler/action/toggle/"]'));
        $this->assertNotNull($this->findStored('custom-manager-create'));
    }

    public function testDetailControllerEditsCommand(): void
    {
        $id = $this->stored('CommandTestOne')->getId();

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/'.$id);
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('command_scheduler_detail_save')->form();
        $form['command_scheduler_detail[arguments]'] = '--edited';
        $this->client->submit($form);

        $this->assertSame('--edited', $this->stored('CommandTestOne')->getArguments());
    }

    public function testApiListAndMonitor(): void
    {
        $this->client->request('GET', '/command-scheduler/api/v2/commands');
        $this->assertResponseIsSuccessful();
        $this->assertCount(5, self::asRows(self::json($this->client->getResponse())['data']));

        $this->client->request('GET', '/command-scheduler/api/v2/monitor');
        $failed = self::asRows(self::json($this->client->getResponse())['commands']);
        $this->assertContains('CommandTestFour', array_column($failed, 'name'));
    }

    public function testAddAndRemoveCommand(): void
    {
        $this->executeCommand(AddCommand::class, [
            'name' => 'custom-manager-add',
            'cmd' => 'about',
            'arguments' => '',
            'cronExpression' => '@daily',
        ]);
        $this->assertNotNull($this->findStored('custom-manager-add'));

        $this->executeCommand(RemoveCommand::class, ['name' => 'custom-manager-add']);
        $this->assertNull($this->findStored('custom-manager-add'));
    }

    public function testListCommand(): void
    {
        $tester = $this->executeCommand(ListCommand::class);

        $this->assertStringContainsString('CommandTestOne', $tester->getDisplay());
        $this->assertStringContainsString('CommandTestFive', $tester->getDisplay());
    }

    public function testDisableCommand(): void
    {
        $this->executeCommand(DisableCommand::class, ['name' => 'CommandTestOne']);

        $this->assertTrue($this->stored('CommandTestOne')->isDisabled());
    }

    public function testUnlockCommand(): void
    {
        $this->executeCommand(UnlockCommand::class, ['name' => 'CommandTestTwo']);

        $this->assertFalse($this->stored('CommandTestTwo')->isLocked());
    }

    public function testExecuteCommandStoresResultInConfiguredManager(): void
    {
        // the fixture "CommandTestFive" (scheduler:test) is excluded by the test configuration: the run fails
        $tester = $this->executeCommand(ExecuteCommand::class, [], Command::FAILURE);

        $this->assertStringContainsString('CommandTestOne', $tester->getDisplay());

        $command = $this->stored('CommandTestOne');
        $this->assertSame(0, $command->getLastReturnCode());
        $this->assertFalse($command->isLocked());
    }

    public function testMonitorCommandFindsFailedCommands(): void
    {
        $tester = $this->executeCommand(MonitorCommand::class, ['--dump' => true]);

        $this->assertStringContainsString('CommandTestFour', $tester->getDisplay());
    }
}
