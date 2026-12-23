<?php

/** @noinspection PhpCSValidationInspection */

namespace Dukecity\CommandSchedulerBundle\Tests\Controller;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Class DetailControllerTest.
 */
class DetailControllerTest extends WebTestCase
{
    protected AbstractDatabaseTool $databaseTool;
    private KernelBrowser $client;

    /**
     * {@inheritdoc}
     */
    public function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects();

        $this->databaseTool = $this->client->getContainer()->get(DatabaseToolCollection::class)->get();
    }

    /**
     * The command select gets a search field from command-select.js (no jQuery / select2).
     */
    public function testCommandSelectIsFilterable(): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');

        $select = $crawler->filter('select#command_scheduler_detail_command');
        $this->assertSame('', $select->attr('data-command-filter'));
        $this->assertSame('Filter commands', $select->attr('data-filter-placeholder'));
        $this->assertGreaterThan(0, $select->filter('optgroup')->count());

        $scripts = $crawler->filter('script[src]')->each(static fn ($script): string => (string) $script->attr('src'));
        $this->assertContains('/bundles/dukecitycommandscheduler/js/command-select.js', $scripts);
        $this->assertStringNotContainsString('jquery', strtolower(implode(' ', $scripts)));
    }

    /**
     * Test "Create a new command" button.
     */
    public function testInitNewScheduledCommand(): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $this->assertEquals(1, $crawler->filter('button[id="command_scheduler_detail_save"]')->count());

        // the form schedules commands: other sites must not frame it (clickjacking)
        self::assertResponseHeaderSame('X-Frame-Options', 'SAMEORIGIN');
        self::assertResponseHeaderSame('Content-Security-Policy', "frame-ancestors 'self'");
    }

    /**
     * Excluded commands (config_test.yml: "lint:yaml") are not offered in the command select.
     */
    public function testExcludedCommandIsHiddenInForm(): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $select = $crawler->filter('select[name="command_scheduler_detail[command]"]');

        $this->assertSame(1, $select->filter('option[value="lint:twig"]')->count());
        $this->assertSame(0, $select->filter('option[value="lint:yaml"]')->count());
    }

    /**
     * Test "Edit a command" action.
     */
    public function testInitEditScheduledCommand(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');

        $this->assertEquals(1, $crawler->filterXPath('//button[@id="command_scheduler_detail_save"]')->count());

        $buttonCrawlerNode = $crawler->selectButton('Save');
        $form = $buttonCrawlerNode->form();
        $fixtureSet = [
            'command_scheduler_detail[name]' => 'CommandTestOne',
            'command_scheduler_detail[command]' => 'debug:container',
            'command_scheduler_detail[arguments]' => '--help',
            'command_scheduler_detail[cronExpression]' => '@daily',
            'command_scheduler_detail[logFile]' => 'one.log',
            'command_scheduler_detail[priority]' => '100',
            'command_scheduler_detail[save]' => '',
            'command_scheduler_detail[pingBackUrl]' => '',
            'command_scheduler_detail[pingBackFailedUrl]' => '',
            'command_scheduler_detail[notes]' => '',
            'command_scheduler_detail[tags]' => 'billing, nightly',
        ];

        // the name can't be changed: disabled, not submitted
        $this->assertSame('CommandTestOne', $crawler->filter('input[name="command_scheduler_detail[name]"]')->attr('value'));
        unset($fixtureSet['command_scheduler_detail[name]']);

        $values = $form->getValues();
        // the CSRF token is random, only check that it is present
        $this->assertNotEmpty($values['command_scheduler_detail[_token]'] ?? null);
        unset($values['command_scheduler_detail[_token]']);
        // detects changes by others, see testChangesMadeWhileTheFormWasOpenAreNotOverwritten()
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $values['command_scheduler_detail[fingerprint]'] ?? '');
        unset($values['command_scheduler_detail[fingerprint]']);

        $this->assertEquals($fixtureSet, $values);
    }

    /**
     * Test new scheduling creation.
     */
    public function testNewSave(): void
    {
        $this->databaseTool->loadFixtures([]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $buttonCrawlerNode = $crawler->selectButton('Save');
        $form = $buttonCrawlerNode->form();

        $form->setValues([
            'command_scheduler_detail[name]' => 'wtc',
            'command_scheduler_detail[command]' => 'about',
            'command_scheduler_detail[arguments]' => '--help',
            'command_scheduler_detail[cronExpression]' => '@daily',
            'command_scheduler_detail[logFile]' => 'wtc.log',
            'command_scheduler_detail[priority]' => '5',
        ]);
        $crawler = $this->client->submit($form);

        $this->assertEquals(1, $crawler->filterXPath('//form[contains(@action, "/command-scheduler/action/toggle/")]')->count());
        $this->assertEquals('wtc', trim($crawler->filter('td')->eq(1)->text()));
    }

    /**
     * The entity constraints (cron expression, log file name, ...) apply to new commands, not only "unique name".
     */
    public function testNewSaveWithInvalidValuesIsRejected(): void
    {
        $this->databaseTool->loadFixtures([]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $form = $crawler->selectButton('Save')->form();
        $form->setValues([
            'command_scheduler_detail[name]' => 'invalid',
            'command_scheduler_detail[command]' => 'about',
            'command_scheduler_detail[cronExpression]' => 'not a cron',
            'command_scheduler_detail[logFile]' => '../escape.log',
        ]);
        $crawler = $this->client->submit($form);

        // the form is shown again with errors, nothing is saved
        $this->assertEquals(1, $crawler->filter('button[id="command_scheduler_detail_save"]')->count());
        $this->assertNull($this->getStoredCommand('invalid'));
    }

    /**
     * The entity constraints also apply when an existing command is edited (guards the default validation group).
     */
    public function testEditSaveWithInvalidValuesIsRejected(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $form = $crawler->selectButton('Save')->form();
        $form->setValues([
            'command_scheduler_detail[cronExpression]' => 'not a cron',
        ]);
        $crawler = $this->client->submit($form);

        $this->assertEquals(1, $crawler->filter('button[id="command_scheduler_detail_save"]')->count());
        $this->assertSame('@daily', $this->getStoredCommand('CommandTestOne')?->getCronExpression());
    }

    private function getStoredCommand(string $name): ?ScheduledCommandInterface
    {
        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(ScheduledCommand::class)->findOneBy(['name' => $name]);
    }

    /**
     * The form schedules commands on the server: a submission without a valid CSRF token must not be saved.
     */
    public function testNewSaveWithoutValidCsrfTokenIsRejected(): void
    {
        $this->databaseTool->loadFixtures([]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $form = $crawler->selectButton('Save')->form();

        $form->setValues([
            'command_scheduler_detail[name]' => 'csrf',
            'command_scheduler_detail[command]' => 'about',
            'command_scheduler_detail[cronExpression]' => '@daily',
            'command_scheduler_detail[_token]' => 'invalid',
        ]);
        $this->client->submit($form);

        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $this->assertNull($em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'csrf']));
    }

    /**
     * Test "Edit and save a scheduling".
     */
    public function testEditSave(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $buttonCrawlerNode = $crawler->selectButton('Save');
        $form = $buttonCrawlerNode->form();

        $form->get('command_scheduler_detail[arguments]')->setValue('--help --quiet');
        $form->get('command_scheduler_detail[cronExpression]')->setValue('* * * * *');
        $crawler = $this->client->submit($form);

        $this->assertEquals(5, $crawler->filterXPath('//form[contains(@action, "/command-scheduler/action/toggle/")]')->count());
        $command = $this->getStoredCommand('CommandTestOne');
        $this->assertSame('* * * * *', $command->getCronExpression());
        $this->assertSame('--help --quiet', $command->getArguments());
    }

    /**
     * The form was opened, then somebody else disabled the command (list, scheduler:disable): saving the stale form
     * must not enable it again.
     */
    public function testChangesMadeWhileTheFormWasOpenAreNotOverwritten(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $form = $crawler->selectButton('Save')->form();

        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $em->getConnection()->executeStatement('UPDATE scheduled_command SET disabled = 1, version = version + 1 WHERE id = 1');

        $form->get('command_scheduler_detail[notes]')->setValue('edited');
        $crawler = $this->client->submit($form);

        $this->assertStringContainsString('changed by someone else', $crawler->filter('.alert-danger')->text());
        $command = $this->getStoredCommand('CommandTestOne');
        $this->assertTrue($command->isDisabled(), 'the change of the other user is kept');
        $this->assertNotSame('edited', $command->getNotes());
    }

    /**
     * An execution changes the entity version (last execution, return code, lock), not the edited values: the form
     * can still be saved.
     */
    public function testAnExecutionWhileTheFormWasOpenIsNoConflict(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $form = $crawler->selectButton('Save')->form();

        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $em->getConnection()->executeStatement("UPDATE scheduled_command SET last_return_code = 0, last_execution = '2026-01-01 10:00:00', version = version + 2 WHERE id = 1");

        $form->get('command_scheduler_detail[notes]')->setValue('edited');
        $this->client->submit($form);

        $this->assertSame('edited', $this->getStoredCommand('CommandTestOne')?->getNotes());
    }

    /**
     * The name of an existing command is shown disabled, and a name in a crafted request is ignored.
     */
    public function testNameOfAnExistingCommandCannotBeChanged(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $this->assertSame('disabled', $crawler->filter('input[name="command_scheduler_detail[name]"]')->attr('disabled'));

        $form = $crawler->selectButton('Save')->form();
        $values = $form->getPhpValues();
        $values['command_scheduler_detail']['name'] = 'renamed';
        $values['command_scheduler_detail']['arguments'] = '--help --quiet';
        $this->client->request('POST', $form->getUri(), $values);

        // saved (the other fields are applied), but not renamed
        $this->assertSame('--help --quiet', $this->getStoredCommand('CommandTestOne')?->getArguments());
        $this->assertNull($this->getStoredCommand('renamed'));
    }

    /**
     * Tags entered in the GUI are persisted and shown as badges in the list.
     */
    public function testEditSaveTags(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $form = $crawler->selectButton('Save')->form();
        $form->get('command_scheduler_detail[tags]')->setValue('billing, nightly, <b>x</b>');
        $crawler = $this->client->submit($form);

        $badges = $crawler->filter('td.tags')->first()->filter('span.badge');
        $this->assertSame(['billing', 'nightly', '<b>x</b>'], $badges->each(static fn ($node) => $node->text()));

        $this->client->getContainer()->get('doctrine')->getManager()->clear();
        $command = $this->client->getContainer()->get('doctrine')->getRepository(ScheduledCommand::class)->find(1);
        $this->assertSame(['billing', 'nightly', '<b>x</b>'], $command->getTags());

        // editing again shows the stored tags
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $this->assertSame('billing, nightly, <b>x</b>', $crawler->filter('input[name="command_scheduler_detail[tags]"]')->attr('value'));
    }

    /**
     * Test that factory service is available in controller.
     */
    public function testFactoryServiceIsAvailable(): void
    {
        $container = $this->client->getContainer()->get('test.service_container');
        $factory = $container->get(ScheduledCommandFactory::class);

        $this->assertInstanceOf(ScheduledCommandFactory::class, $factory);
        $this->assertInstanceOf(ScheduledCommandInterface::class, $factory->create());
    }

    /**
     * Test that creating a new command uses the factory and returns correct entity type.
     */
    public function testNewCommandUsesFactory(): void
    {
        $this->databaseTool->loadFixtures([]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $buttonCrawlerNode = $crawler->selectButton('Save');
        $form = $buttonCrawlerNode->form();

        $form->setValues([
            'command_scheduler_detail[name]' => 'factory-test',
            'command_scheduler_detail[command]' => 'about',
            'command_scheduler_detail[arguments]' => '',
            'command_scheduler_detail[cronExpression]' => '@daily',
            'command_scheduler_detail[logFile]' => '',
            'command_scheduler_detail[priority]' => '0',
        ]);
        $crawler = $this->client->submit($form);

        // Verify redirect to list with new entry
        $this->assertEquals(1, $crawler->filterXPath('//form[contains(@action, "/command-scheduler/action/toggle/")]')->count());

        // Verify the entity was created and is of correct type
        $container = $this->client->getContainer()->get('test.service_container');
        $em = $container->get('doctrine')->getManager();
        $entity = $em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'factory-test']);

        $this->assertInstanceOf(ScheduledCommandInterface::class, $entity);
        $this->assertInstanceOf(ScheduledCommand::class, $entity);
        $this->assertSame('factory-test', $entity->getName());
        $this->assertSame('about', $entity->getCommand());
    }

    /**
     * Test that editing an existing command works with interface-typed entity.
     */
    public function testEditExistingCommandWorksWithInterface(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        // First, verify entity is loaded via interface
        $container = $this->client->getContainer()->get('test.service_container');
        $em = $container->get('doctrine')->getManager();
        $entity = $em->getRepository(ScheduledCommand::class)->find(1);

        $this->assertInstanceOf(ScheduledCommandInterface::class, $entity);

        // Edit the command
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $buttonCrawlerNode = $crawler->selectButton('Save');
        $form = $buttonCrawlerNode->form();

        $form->get('command_scheduler_detail[arguments]')->setValue('--updated');
        $this->client->submit($form);

        // Verify the change was persisted
        $em->clear();
        $updatedEntity = $em->getRepository(ScheduledCommand::class)->find(1);

        $this->assertInstanceOf(ScheduledCommandInterface::class, $updatedEntity);
        $this->assertSame('--updated', $updatedEntity->getArguments());
    }

    /**
     * An unknown id is not a "new" form (saving it would create another command).
     */
    public function testUnknownIdIsNotFound(): void
    {
        $this->client->request('GET', '/command-scheduler/detail/edit/999');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/command-scheduler/detail/edit/abc');
        self::assertResponseStatusCodeSame(404);
    }
}
