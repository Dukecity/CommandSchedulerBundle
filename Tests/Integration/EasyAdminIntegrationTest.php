<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Integration;

use App\Controller\Admin\ScheduledCommandCrudController;
use App\Tests\App\AppKernelEasyAdmin;
use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Tests the EasyAdmin CRUD controller template (Resources/doc/integrations/easyadmin/) in a real EasyAdmin app.
 */
class EasyAdminIntegrationTest extends WebTestCase
{
    use TypedTestHelpers;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected static function getKernelClass(): string
    {
        return AppKernelEasyAdmin::class;
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();

        self::service(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);
        $this->em = self::entityManager();

        // EasyAdmin 5 builds its dashboard/route map while loading the routes (normally during cache:warmup);
        // load them before generating admin URLs outside a request
        self::service(RouterInterface::class, 'router')->getRouteCollection();

        $this->client->loginUser(new InMemoryUser('admin', 'admin', ['ROLE_ADMIN']));
    }

    private function indexUrl(): string
    {
        return self::service(AdminUrlGenerator::class)
            ->setController(ScheduledCommandCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl();
    }

    private function index(): Crawler
    {
        $crawler = $this->client->request('GET', $this->indexUrl());
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * Form of a custom action ("execute", "unlock", "toggle") for the given command id.
     */
    private function actionForm(Crawler $crawler, string $action, int $id): Crawler
    {
        return $crawler->filter('form[action]')->reduce(
            static fn (Crawler $form): bool => (bool) preg_match('#/'.$id.'/'.$action.'(\?|$)#', (string) $form->attr('action'))
        );
    }

    private function submitAction(string $action, int $id): void
    {
        $form = $this->actionForm($this->index(), $action, $id);
        $this->assertCount(1, $form, sprintf('one "%s" form for command %d', $action, $id));
        $this->assertSame('post', strtolower((string) $form->attr('method')));

        $this->client->request('POST', (string) $form->attr('action'));
    }

    private function reload(int $id): ScheduledCommand
    {
        $this->em->clear();

        return self::findCommand($id, $this->em);
    }

    public function testIndexListsCommandsWithPostActions(): void
    {
        $crawler = $this->index();

        $this->assertStringContainsString('CommandTestOne', $crawler->text());
        $this->assertStringContainsString('CommandTestFive', $crawler->text());

        // execute + toggle for every command, rendered as POST forms with a CSRF token in the URL
        foreach ([1, 2, 3, 4, 5] as $id) {
            // fixture 3 is disabled: no "execute"
            $this->assertCount(3 === $id ? 0 : 1, $this->actionForm($crawler, 'execute', $id));
            foreach (3 === $id ? ['toggle'] : ['execute', 'toggle'] as $action) {
                $form = $this->actionForm($crawler, $action, $id);
                $this->assertCount(1, $form, sprintf('%s form for command %d', $action, $id));
                $this->assertSame('post', strtolower((string) $form->attr('method')));
                $this->assertStringContainsString('_token=', (string) $form->attr('action'));
            }
        }

        // unlock only for the locked command (fixture 2)
        $this->assertCount(1, $this->actionForm($crawler, 'unlock', 2));
        $this->assertCount(0, $this->actionForm($crawler, 'unlock', 1));
    }

    public function testExecute(): void
    {
        $this->assertFalse($this->reload(1)->isExecuteImmediately());

        $this->submitAction('execute', 1);

        $this->assertResponseRedirects();
        $this->assertTrue($this->reload(1)->isExecuteImmediately());
    }

    public function testUnlock(): void
    {
        $this->assertTrue($this->reload(2)->isLocked());

        $this->submitAction('unlock', 2);

        $this->assertResponseRedirects();
        $this->assertFalse($this->reload(2)->isLocked());
    }

    public function testToggle(): void
    {
        $this->assertFalse($this->reload(1)->isDisabled());

        $this->submitAction('toggle', 1);
        $this->assertResponseRedirects();
        $this->assertTrue($this->reload(1)->isDisabled());

        $this->submitAction('toggle', 1);
        $this->assertFalse($this->reload(1)->isDisabled());
    }

    /**
     * Disabled after the page was loaded: the flag would run the command as soon as somebody enables it.
     */
    public function testExecuteOfADisabledCommandIsRefused(): void
    {
        $url = (string) $this->actionForm($this->index(), 'execute', 1)->attr('action');
        $this->reload(1)->setDisabled(true);
        $this->em->flush();

        $this->client->request('POST', $url);

        $this->assertResponseRedirects();
        $this->assertFalse($this->reload(1)->isExecuteImmediately());
    }

    /**
     * The tokens are part of the URL (access logs): each is only valid for its action and command.
     */
    public function testCsrfTokenIsOnlyValidForItsActionAndCommand(): void
    {
        $crawler = $this->index();
        $token = static function (Crawler $form): string {
            parse_str((string) parse_url((string) $form->attr('action'), PHP_URL_QUERY), $query);

            return is_string($query['_token'] ?? null) ? $query['_token'] : '';
        };
        $execute = (string) $this->actionForm($crawler, 'execute', 1)->attr('action');

        foreach ([['toggle', 1], ['execute', 2]] as [$action, $id]) {
            $other = $token($this->actionForm($crawler, $action, $id));
            $this->assertNotSame('', $other);

            $this->client->request('POST', (string) preg_replace('/_token=[^&]+/', '_token='.rawurlencode($other), $execute));

            $this->assertResponseStatusCodeSame(403);
        }
        $this->assertFalse($this->reload(1)->isExecuteImmediately());
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $url = (string) $this->actionForm($this->index(), 'execute', 1)->attr('action');
        $url = (string) preg_replace('/_token=[^&]+/', '_token=invalid', $url);

        $this->client->request('POST', $url);

        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->reload(1)->isExecuteImmediately());
    }

    public function testMissingCsrfTokenIsRejected(): void
    {
        $url = (string) $this->actionForm($this->index(), 'execute', 1)->attr('action');
        $url = (string) preg_replace('/[?&]_token=[^&]+/', '', $url);

        $this->client->request('POST', $url);

        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->reload(1)->isExecuteImmediately());
    }

    public function testActionsAreNotReachableWithGet(): void
    {
        $url = (string) $this->actionForm($this->index(), 'execute', 1)->attr('action');

        $this->client->request('GET', $url);

        $this->assertResponseStatusCodeSame(405);
        $this->assertFalse($this->reload(1)->isExecuteImmediately());
    }

    public function testNonAdminIsDenied(): void
    {
        $url = (string) $this->actionForm($this->index(), 'execute', 1)->attr('action');

        $this->client->loginUser(new InMemoryUser('user', 'user', ['ROLE_USER']));
        $this->client->request('GET', $this->indexUrl());
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', $url);
        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->reload(1)->isExecuteImmediately());
    }

    /**
     * The entity validation also applies to EasyAdmin forms (here: log file traversal).
     */
    public function testEditFormValidatesLogFile(): void
    {
        $form = $this->editForm(1);
        $form['ScheduledCommand[logFile]'] = '../../public/x.log';
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('one.log', $this->reload(1)->getLogFile());
    }

    private function editForm(int $id): \Symfony\Component\DomCrawler\Form
    {
        $editUrl = self::service(AdminUrlGenerator::class)
            ->setController(ScheduledCommandCrudController::class)
            ->setAction(Action::EDIT)
            ->setEntityId($id)
            ->generateUrl();

        $crawler = $this->client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();

        return $crawler->filter('form[name="ScheduledCommand"]')->form();
    }

    /**
     * Saving with empty optional fields (notes, arguments, ping back URLs) works.
     */
    public function testEditSaveWithEmptyOptionalFields(): void
    {
        $form = $this->editForm(1);
        $form['ScheduledCommand[notes]'] = '';
        $form['ScheduledCommand[arguments]'] = '';
        $form['ScheduledCommand[cronExpression]'] = '@hourly';
        $this->client->submit($form);

        $this->assertResponseRedirects();
        $command = $this->reload(1);
        $this->assertSame('@hourly', $command->getCronExpression());
        $this->assertSame('', $command->getNotes());
    }

    /**
     * Tags are listed on the index and can be edited (one input per tag).
     */
    public function testTags(): void
    {
        $this->assertStringContainsString('billing', $this->index()->filter('table')->text());

        $form = $this->editForm(1);
        $this->assertSame('billing', $form->getValues()['ScheduledCommand[tags][0]']);
        $form['ScheduledCommand[tags][0]'] = ' weekly ';
        $form['ScheduledCommand[tags][1]'] = '';
        $this->client->submit($form);

        $this->assertResponseRedirects();
        $this->assertSame(['weekly'], $this->reload(1)->getTags());
    }

    /**
     * Emptied required fields show validation errors instead of a server error.
     */
    public function testEditEmptyRequiredFieldsShowValidationErrors(): void
    {
        $form = $this->editForm(1);
        $form['ScheduledCommand[name]'] = '';
        $form['ScheduledCommand[cronExpression]'] = '';
        $form['ScheduledCommand[priority]'] = '';
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $command = $this->reload(1);
        $this->assertSame('CommandTestOne', $command->getName());
        $this->assertSame('@daily', $command->getCronExpression());
    }
}
