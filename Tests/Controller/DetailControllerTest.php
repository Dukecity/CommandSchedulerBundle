<?php

/** @noinspection PhpCSValidationInspection */

namespace Dukecity\CommandSchedulerBundle\Tests\Controller;

use Dukecity\CommandSchedulerBundle\DependencyInjection\Configuration;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * Class DetailControllerTest.
 */
class DetailControllerTest extends WebTestCase
{
    use TypedTestHelpers;

    protected AbstractDatabaseTool $databaseTool;
    private KernelBrowser $client;

    /**
     * {@inheritdoc}
     */
    public function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects();

        $this->databaseTool = self::databaseTool();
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
        $this->assertCount(1, $crawler->filter('button[id="command_scheduler_detail_save"]'));

        // the form schedules commands: other sites must not frame it (clickjacking)
        self::assertResponseHeaderSame('X-Frame-Options', 'SAMEORIGIN');
        self::assertResponseHeaderSame('Content-Security-Policy', Configuration::DEFAULT_CONTENT_SECURITY_POLICY);
    }

    /**
     * Excluded commands (config_test.yml: "lint:yaml") are not offered in the command select.
     */
    public function testExcludedCommandIsHiddenInForm(): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit');
        $select = $crawler->filter('select[name="command_scheduler_detail[command]"]');

        $this->assertCount(1, $select->filter('option[value="lint:twig"]'));
        $this->assertCount(0, $select->filter('option[value="lint:yaml"]'));
    }

    /**
     * Test "Edit a command" action.
     */
    public function testInitEditScheduledCommand(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');

        $this->assertCount(1, $crawler->filterXPath('//button[@id="command_scheduler_detail_save"]'));

        $buttonCrawlerNode = $crawler->selectButton('Save');
        $form = $buttonCrawlerNode->form();
        $fixtureSet = [
            'command_scheduler_detail[name]' => 'CommandTestOne',
            'command_scheduler_detail[command]' => 'debug:event-dispatcher',
            'command_scheduler_detail[arguments]' => '--help',
            'command_scheduler_detail[cronExpression]' => '@daily',
            'command_scheduler_detail[logFile]' => 'one.log',
            'command_scheduler_detail[priority]' => '100',
            'command_scheduler_detail[timeout]' => '',
            'command_scheduler_detail[catchUp]' => '1',
            'command_scheduler_detail[save]' => '',
            'command_scheduler_detail[pingBackUrl]' => '',
            'command_scheduler_detail[pingBackFailedUrl]' => '',
            'command_scheduler_detail[notes]' => '',
            'command_scheduler_detail[tags]' => 'billing, nightly',
            'command_scheduler_detail[retries]' => '0',
            'command_scheduler_detail[retryDelay]' => '60',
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
        $this->assertCount(1, $crawler->filter('button[id="command_scheduler_detail_save"]'));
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

        $this->assertCount(1, $crawler->filter('button[id="command_scheduler_detail_save"]'));
        $this->assertSame('@daily', $this->getStoredCommand('CommandTestOne')?->getCronExpression());
    }

    /**
     * The form uses the Bootstrap 5 theme: every field is styled and an error is shown next to its field.
     */
    public function testFormUsesTheBootstrapTheme(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        foreach (['name', 'logFile', 'priority', 'timeout', 'retries', 'retryDelay', 'tags', 'arguments', 'cronExpression', 'pingBackUrl', 'pingBackFailedUrl', 'notes'] as $field) {
            $this->assertStringContainsString('form-control', (string) $crawler->filter('#command_scheduler_detail_'.$field)->attr('class'), $field);
        }
        $this->assertStringContainsString('form-select', (string) $crawler->filter('#command_scheduler_detail_command')->attr('class'));
        foreach (['executeImmediately', 'disabled', 'catchUp'] as $field) {
            $this->assertStringContainsString('form-check-input', (string) $crawler->filter('#command_scheduler_detail_'.$field)->attr('class'), $field);
        }
        $this->assertSame('Settings', trim($crawler->filter('.card-header')->eq(1)->text()));

        $form = $crawler->selectButton('Save')->form();
        $form->setValues(['command_scheduler_detail[cronExpression]' => 'not a cron']);
        $crawler = $this->client->submit($form);

        $this->assertStringContainsString('is-invalid', (string) $crawler->filter('#command_scheduler_detail_cronExpression')->attr('class'));
        $this->assertStringContainsString('not a valid cron expression', $crawler->filter('.invalid-feedback')->text());
    }

    private function getStoredCommand(string $name): ?ScheduledCommandInterface
    {
        $em = self::entityManager();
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

        $em = self::entityManager();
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

        $form['command_scheduler_detail[arguments]'] = '--help --quiet';
        $form['command_scheduler_detail[cronExpression]'] = '* * * * *';
        $crawler = $this->client->submit($form);

        $this->assertEquals(5, $crawler->filterXPath('//form[contains(@action, "/command-scheduler/action/toggle/")]')->count());
        $command = $this->getStoredCommand('CommandTestOne');
        $this->assertNotNull($command);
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

        self::entityManager()->getConnection()->executeStatement('UPDATE scheduled_command SET disabled = TRUE, version = version + 1 WHERE id = 1');

        $form['command_scheduler_detail[notes]'] = 'edited';
        $crawler = $this->client->submit($form);

        $this->assertStringContainsString('changed by someone else', $crawler->filter('.alert-danger')->text());
        $command = $this->getStoredCommand('CommandTestOne');
        $this->assertNotNull($command);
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

        self::entityManager()->getConnection()->executeStatement("UPDATE scheduled_command SET last_return_code = 0, last_execution = '2026-01-01 10:00:00', version = version + 2 WHERE id = 1");

        $form['command_scheduler_detail[notes]'] = 'edited';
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
        $form['command_scheduler_detail[tags]'] = 'billing, nightly, <b>x</b>';
        $crawler = $this->client->submit($form);

        $badges = $crawler->filter('td.tags')->first()->filter('span.badge');
        $this->assertSame(['billing', 'nightly', '<b>x</b>'], $badges->each(static fn ($node) => $node->text()));

        self::entityManager()->clear();
        $command = self::findCommand(1);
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
        $this->assertInstanceOf(ScheduledCommandFactory::class, self::getContainer()->get(ScheduledCommandFactory::class));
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
        $em = self::entityManager();
        $entity = self::findCommandByName('factory-test', $em);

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
        $em = self::entityManager();
        $entity = self::findCommand(1, $em);

        // Edit the command
        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $buttonCrawlerNode = $crawler->selectButton('Save');
        $form = $buttonCrawlerNode->form();

        $form['command_scheduler_detail[arguments]'] = '--updated';
        $this->client->submit($form);

        // Verify the change was persisted
        $em->clear();
        $updatedEntity = self::findCommand(1, $em);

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
        // larger than the INTEGER column: PostgreSQL failed with "out of range" (500)
        $this->client->request('GET', '/command-scheduler/detail/edit/'.(ScheduledCommandStore::MAX_ID + 1));
        self::assertResponseStatusCodeSame(404);
    }

    public function testEditSaveTimeoutAndCatchUp(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $form = $crawler->selectButton('Save')->form();
        $form['command_scheduler_detail[timeout]'] = '600';
        $catchUp = $form['command_scheduler_detail[catchUp]'];
        $this->assertInstanceOf(ChoiceFormField::class, $catchUp);
        $catchUp->untick();
        $this->client->submit($form);

        self::entityManager()->clear();
        $command = self::findCommand(1);
        $this->assertSame(600, $command->getTimeout());
        $this->assertFalse($command->isCatchUp());
    }

    public function testTimeoutMustBePositive(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $form = $crawler->selectButton('Save')->form();
        $form['command_scheduler_detail[timeout]'] = '0';
        $crawler = $this->client->submit($form);

        // the form is shown again, nothing is saved
        $this->assertCount(1, $crawler->filter('button[id="command_scheduler_detail_save"]'));
        self::entityManager()->clear();
        $this->assertNull(self::findCommand(1)->getTimeout());
    }

    /**
     * The violations of the bundle constraints are translated (validators.*.xlf).
     */
    public function testValidationMessagesAreTranslated(): void
    {
        $this->databaseTool->loadFixtures([]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        $form = $crawler->selectButton('Speichern')->form();
        $form->setValues([
            'command_scheduler_detail[name]' => 'invalid-de',
            'command_scheduler_detail[command]' => 'about',
            'command_scheduler_detail[cronExpression]' => 'not a cron',
        ]);
        $crawler = $this->client->submit($form, serverParameters: ['HTTP_ACCEPT_LANGUAGE' => 'de']);

        $this->assertStringContainsString('Der Wert "not a cron" ist kein gültiger Cron-Ausdruck.', $crawler->text());
    }

    /**
     * A command defined in code: the form says that the sync overwrites its definition.
     */
    public function testCommandDefinedInCodeShowsANote(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $this->assertCount(0, $crawler->filter('.alert-info'));

        self::findCommand(1)->setDefinedInCode(true);
        self::entityManager()->flush();

        $crawler = $this->client->request('GET', '/command-scheduler/detail/edit/1');
        $this->assertStringContainsString('This command is defined in code (scheduler:sync)', $crawler->filter('.alert-info')->text());
    }
}
