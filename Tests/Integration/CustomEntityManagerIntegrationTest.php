<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Integration;

use App\Tests\App\AppKernelCustomManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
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
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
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

        $container = $this->client->getContainer()->get('test.service_container');

        /** @var ManagerRegistry $doctrine */
        $doctrine = $container->get('doctrine');
        $this->em = $doctrine->getManager(self::MANAGER);

        new SchemaTool($this->em)->updateSchema($this->em->getMetadataFactory()->getAllMetadata());

        $container->get(DatabaseToolCollection::class)
            ->get(self::MANAGER)
            ->loadFixtures([LoadScheduledCommandData::class]);
    }

    private function findCommand(string $name): ?ScheduledCommand
    {
        $this->em->clear();

        return $this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => $name]);
    }

    private function executeCommand(string $commandClass, array $arguments = [], int $expectedExitCode = Command::SUCCESS): CommandTester
    {
        $cmd = $this->client->getContainer()->get('test.service_container')->get($commandClass);
        $cmd->setApplication(new Application(self::$kernel));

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
        /** @var ManagerRegistry $doctrine */
        $doctrine = $this->client->getContainer()->get('doctrine');

        $this->assertSame($this->em, $doctrine->getManagerForClass(ScheduledCommand::class));
        $this->assertTrue(
            $doctrine->getManager('default')->getMetadataFactory()->isTransient(ScheduledCommand::class),
            'The scheduler entity must not be mapped on the default entity manager'
        );
        $this->assertFalse(
            $doctrine->getConnection('default')->createSchemaManager()->tablesExist(['scheduled_command']),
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
        $this->assertFalse($this->client->getContainer()->get('test.service_container')->has(ExecutionHistory::class));
    }

    public function testQueryServiceUsesConfiguredManager(): void
    {
        $queryService = $this->client->getContainer()->get('test.service_container')
            ->get(ScheduledCommandStore::class);

        $this->assertCount(1, $queryService->findLockedCommand());
        $this->assertNotEmpty($queryService->findEnabledCommand());
        $this->assertSame('CommandTestFour', $queryService->findFailedCommand()[0]->getName());
    }

    public function testListControllerShowsCommands(): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/list');

        $this->assertResponseIsSuccessful();
        $this->assertSame(5, $crawler->filter('form[action^="/command-scheduler/action/toggle/"]')->count());
    }

    public function testListControllerToggle(): void
    {
        $id = $this->findCommand('CommandTestOne')->getId();

        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $form = $crawler->filter(sprintf('form[action="/command-scheduler/action/toggle/%d"]', $id))->form();
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->findCommand('CommandTestOne')->isDisabled());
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

        $this->assertSame(6, $crawler->filter('form[action^="/command-scheduler/action/toggle/"]')->count());
        $this->assertNotNull($this->findCommand('custom-manager-create'));
    }

    public function testDetailControllerEditsCommand(): void
    {
        $id = $this->findCommand('CommandTestOne')->getId();

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/'.$id);
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('command_scheduler_detail_save')->form();
        $form->get('command_scheduler_detail[arguments]')->setValue('--edited');
        $this->client->submit($form);

        $this->assertSame('--edited', $this->findCommand('CommandTestOne')->getArguments());
    }

    public function testApiListAndMonitor(): void
    {
        $this->client->request('GET', '/command-scheduler/api/list');
        $this->assertResponseIsSuccessful();
        $this->assertCount(5, json_decode($this->client->getResponse()->getContent(), true));

        $this->client->request('GET', '/command-scheduler/monitor');
        $failed = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('CommandTestFour', $failed);
    }

    public function testAddAndRemoveCommand(): void
    {
        $this->executeCommand(AddCommand::class, [
            'name' => 'custom-manager-add',
            'cmd' => 'about',
            'arguments' => '',
            'cronExpression' => '@daily',
        ]);
        $this->assertNotNull($this->findCommand('custom-manager-add'));

        $this->executeCommand(RemoveCommand::class, ['name' => 'custom-manager-add']);
        $this->assertNull($this->findCommand('custom-manager-add'));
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

        $this->assertTrue($this->findCommand('CommandTestOne')->isDisabled());
    }

    public function testUnlockCommand(): void
    {
        $this->executeCommand(UnlockCommand::class, ['name' => 'CommandTestTwo']);

        $this->assertFalse($this->findCommand('CommandTestTwo')->isLocked());
    }

    public function testExecuteCommandStoresResultInConfiguredManager(): void
    {
        // the fixture "CommandTestFive" (scheduler:test) is excluded by the test configuration: the run fails
        $tester = $this->executeCommand(ExecuteCommand::class, [], Command::FAILURE);

        $this->assertStringContainsString('CommandTestOne', $tester->getDisplay());

        $command = $this->findCommand('CommandTestOne');
        $this->assertSame(0, $command->getLastReturnCode());
        $this->assertFalse($command->isLocked());
    }

    public function testMonitorCommandFindsFailedCommands(): void
    {
        $tester = $this->executeCommand(MonitorCommand::class, ['--dump' => true]);

        $this->assertStringContainsString('CommandTestFour', $tester->getDisplay());
    }
}
