<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Integration;

use App\Tests\App\AppKernelCustomEntity;
use App\Tests\App\TestPaths;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Dukecity\CommandSchedulerBundle\Entity\History\ScheduledCommandExecution;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Exception\InvalidScheduledCommandException;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Tests\Entity\TestCustomScheduledCommand;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Integration tests for custom entity extensibility.
 * These tests verify that a custom entity class works through the full stack
 * when configured via scheduled_command_class.
 */
class CustomEntityIntegrationTest extends WebTestCase
{
    use TypedTestHelpers;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private static bool $schemaCreated = false;

    protected static function getKernelClass(): string
    {
        return AppKernelCustomEntity::class;
    }

    public static function setUpBeforeClass(): void
    {
        // Ensure we start with a fresh database for custom entity tests
        $dbPath = TestPaths::buildDir().'/test_custom_entity.db';
        if (file_exists($dbPath)) {
            unlink($dbPath);
        }
        self::$schemaCreated = false;
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects();

        $this->em = self::entityManager();

        // Sync the schema manually on first run to ensure custom columns exist
        if (!self::$schemaCreated) {
            new SchemaTool($this->em)->updateSchema($this->em->getMetadataFactory()->getAllMetadata());
            self::$schemaCreated = true;
        }

        $this->em->createQuery('DELETE FROM '.TestCustomScheduledCommand::class)->execute();
    }

    /**
     * Test that the configured entity class parameter is correct.
     */
    public function testScheduledCommandClassIsConfigured(): void
    {
        $container = $this->client->getContainer();
        $configuredClass = $container->getParameter('dukecity_command_scheduler.scheduled_command_class');

        $this->assertSame(TestCustomScheduledCommand::class, $configuredClass);
    }

    /**
     * With a custom entity class, the bundle entity must not be mapped (it would create a second
     * "scheduled_command" table in migrations).
     */
    public function testBundleEntityIsNotMappedWithCustomEntity(): void
    {
        $metadataFactory = $this->em->getMetadataFactory();

        $this->assertTrue($metadataFactory->isTransient(ScheduledCommand::class));
        $this->assertFalse($metadataFactory->isTransient(TestCustomScheduledCommand::class));

        $mappedClasses = array_map(
            static fn ($metadata): string => $metadata->getName(),
            $metadataFactory->getAllMetadata()
        );
        $this->assertNotContains(ScheduledCommand::class, $mappedClasses);
    }

    /**
     * "execution_history" with a custom entity class: the history entity is mapped, executions are recorded.
     */
    public function testExecutionHistoryWorksWithCustomEntity(): void
    {
        $mappedClasses = array_map(
            static fn ($metadata): string => $metadata->getName(),
            $this->em->getMetadataFactory()->getAllMetadata()
        );
        $this->assertContains(ScheduledCommandExecution::class, $mappedClasses);

        $command = new TestCustomScheduledCommand();
        $command->setName('custom-history')->setCommand('debug:event-dispatcher')->setCronExpression('@daily');
        $this->em->persist($command);
        $this->em->flush();

        self::service(CommandSchedulerExecution::class)->execute($command, 'test');

        $history = self::service(ExecutionHistory::class);
        $this->assertSame('custom-history', $history->findLatest($command->getId())[0]->getName());
    }

    /**
     * Custom entities have no UniqueEntity constraint: the manager still refuses a duplicate name.
     */
    public function testManagerRejectsDuplicateNameOfCustomEntity(): void
    {
        $factory = self::service(ScheduledCommandFactory::class);
        $manager = self::service(ScheduledCommandManager::class);

        $first = $factory->create()->setName('duplicate')->setCommand('about')->setCronExpression('@daily');
        $manager->create($first);

        $second = $factory->create()->setName('duplicate')->setCommand('about')->setCronExpression('@daily');

        $this->expectException(InvalidScheduledCommandException::class);
        $this->expectExceptionMessage(ScheduledCommandManager::DUPLICATE_NAME_MESSAGE);
        $manager->create($second);
    }

    /**
     * Test that the factory creates the custom entity type.
     */
    public function testFactoryCreatesCustomEntity(): void
    {
        $factory = self::service(ScheduledCommandFactory::class);

        $entity = $factory->create();

        $this->assertInstanceOf(TestCustomScheduledCommand::class, $entity);
    }

    /**
     * Test that custom entity persists to database via repository.
     */
    public function testCustomEntityPersistsViaRepository(): void
    {
        $factory = self::service(ScheduledCommandFactory::class);

        /** @var TestCustomScheduledCommand $entity */
        $entity = $factory->create();
        $entity->setName('test-persist')
            ->setCommand('about')
            ->setCronExpression('@daily')
            ->setCustomField('custom-value')
            ->setCategory('test-category');

        $this->em->persist($entity);
        $this->em->flush();
        $entityId = $entity->getId();

        // Clear entity manager to force reload from database
        $this->em->clear();

        $repository = $this->em->getRepository(TestCustomScheduledCommand::class);
        $loadedEntity = $repository->find($entityId);

        $this->assertInstanceOf(TestCustomScheduledCommand::class, $loadedEntity);
        $this->assertSame('test-persist', $loadedEntity->getName());
        $this->assertSame('about', $loadedEntity->getCommand());
        $this->assertSame('@daily', $loadedEntity->getCronExpression());
        $this->assertSame('custom-value', $loadedEntity->getCustomField());
        $this->assertSame('test-category', $loadedEntity->getCategory());
    }

    /**
     * Test that custom fields are correctly saved and loaded.
     */
    public function testCustomFieldsSaveAndLoad(): void
    {
        $factory = self::service(ScheduledCommandFactory::class);

        /** @var TestCustomScheduledCommand $entity */
        $entity = $factory->create();
        $entity->setName('custom-fields-test')
            ->setCommand('debug:event-dispatcher')
            ->setCronExpression('* * * * *')
            ->setCustomField('my-custom-value')
            ->setCategory('my-category');

        $this->em->persist($entity);
        $this->em->flush();
        $this->em->clear();

        // Query by custom field
        $repository = $this->em->getRepository(TestCustomScheduledCommand::class);
        $found = $repository->findOneBy(['customField' => 'my-custom-value']);

        $this->assertNotNull($found);
        $this->assertSame('custom-fields-test', $found->getName());
        $this->assertSame('my-category', $found->getCategory());
    }

    /**
     * Test that ResolveTargetEntity configuration is correctly set up.
     */
    public function testResolveTargetEntityIsConfigured(): void
    {
        $factory = self::service(ScheduledCommandFactory::class);

        /** @var TestCustomScheduledCommand $entity */
        $entity = $factory->create();
        $entity->setName('resolve-target-test')
            ->setCommand('about')
            ->setCronExpression('@daily');

        $this->em->persist($entity);
        $this->em->flush();
        $this->em->clear();

        // Verify the resolve_target_entities parameter is configured correctly
        $resolveTargetEntities = self::asArray($this->client->getContainer()->getParameter('doctrine.orm.resolve_target_entities'));
        $this->assertArrayHasKey(ScheduledCommandInterface::class, $resolveTargetEntities);
        $this->assertSame(TestCustomScheduledCommand::class, $resolveTargetEntities[ScheduledCommandInterface::class]);

        // Verify repository returns custom entity instances
        $repository = $this->em->getRepository(TestCustomScheduledCommand::class);
        $entities = $repository->findAll();

        $this->assertNotEmpty($entities);
    }

    /**
     * Test that custom entity works with HTTP controller - create new command.
     */
    public function testCustomEntityWorksWithControllerCreate(): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');

        // Debug: check response
        $this->assertResponseIsSuccessful();

        // Check if form exists
        $this->assertGreaterThan(0, $crawler->filter('form')->count(), 'Form should exist on page');

        $buttonCrawlerNode = $crawler->selectButton('command_scheduler_detail_save');
        $form = $buttonCrawlerNode->form();

        $form->setValues([
            'command_scheduler_detail[name]' => 'http-create-test',
            'command_scheduler_detail[command]' => 'about',
            'command_scheduler_detail[arguments]' => '',
            'command_scheduler_detail[cronExpression]' => '@daily',
            'command_scheduler_detail[logFile]' => '',
            'command_scheduler_detail[priority]' => '0',
        ]);

        $crawler = $this->client->submit($form);

        // Verify redirect to list with new entry
        $this->assertEquals(
            1,
            $crawler->filterXPath('//form[contains(@action, "/command-scheduler/action/toggle/")]')->count()
        );

        // Verify entity is correct type in database
        $this->em->clear();
        $repository = $this->em->getRepository(TestCustomScheduledCommand::class);
        $entity = $repository->findOneBy(['name' => 'http-create-test']);

        $this->assertInstanceOf(TestCustomScheduledCommand::class, $entity);
        $this->assertSame('http-create-test', $entity->getName());
        $this->assertSame('about', $entity->getCommand());
    }

    /**
     * Test that editing existing custom entity works via HTTP.
     */
    public function testCustomEntityWorksWithControllerEdit(): void
    {
        // First create an entity directly
        $factory = self::service(ScheduledCommandFactory::class);

        /** @var TestCustomScheduledCommand $entity */
        $entity = $factory->create();
        $entity->setName('http-edit-test')
            ->setCommand('about')
            ->setCronExpression('@daily')
            ->setCustomField('before-edit');

        $this->em->persist($entity);
        $this->em->flush();
        $entityId = $entity->getId();
        $this->em->clear();

        // Edit via HTTP
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/'.$entityId);
        $this->assertResponseIsSuccessful();

        $buttonCrawlerNode = $crawler->selectButton('command_scheduler_detail_save');
        $form = $buttonCrawlerNode->form();

        $form['command_scheduler_detail[arguments]'] = '--edited';
        $this->client->submit($form);

        // Verify changes persisted
        $this->em->clear();
        $repository = $this->em->getRepository(TestCustomScheduledCommand::class);
        $updatedEntity = $repository->find($entityId);

        $this->assertInstanceOf(TestCustomScheduledCommand::class, $updatedEntity);
        $this->assertSame('--edited', $updatedEntity->getArguments());
        // Custom field should be preserved
        $this->assertSame('before-edit', $updatedEntity->getCustomField());
    }

    /**
     * Option "content_security_policy: null" (config_custom_entity.yml): only the clickjacking protection.
     */
    public function testContentSecurityPolicyCanBeReduced(): void
    {
        $this->client->request('GET', '/command-scheduler/list');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Security-Policy', "frame-ancestors 'self'");
    }

    /**
     * The form constraints don't know the unique name of a custom entity: the error of the manager is shown at the field.
     */
    public function testDuplicateNameIsShownInTheForm(): void
    {
        $first = self::service(ScheduledCommandFactory::class)->create()->setName('duplicate')->setCommand('about')->setCronExpression('@daily');
        self::service(ScheduledCommandManager::class)->create($first);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $form = $crawler->selectButton('Save')->form();
        $form->setValues([
            'command_scheduler_detail[name]' => 'duplicate',
            'command_scheduler_detail[command]' => 'about',
            'command_scheduler_detail[cronExpression]' => '@daily',
        ]);
        $crawler = $this->client->submit($form);

        $this->assertCount(1, $crawler->filter('button[id="command_scheduler_detail_save"]'));
        $this->assertStringContainsString(ScheduledCommandManager::DUPLICATE_NAME_MESSAGE, $crawler->text());
        $this->em->clear();
        $this->assertCount(1, $this->em->getRepository(TestCustomScheduledCommand::class)->findBy(['name' => 'duplicate']));
    }
}
