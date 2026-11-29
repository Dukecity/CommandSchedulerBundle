<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Controller;

use Doctrine\ORM\EntityManager;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Class ListControllerTest.
 */
class ListControllerTest extends WebTestCase
{
    protected AbstractDatabaseTool $databaseTool;
    private KernelBrowser $client;
    private EntityManager $em;

    /**
     * {@inheritdoc}
     */
    public function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects();

        $this->em = static::$kernel->getContainer()->get('doctrine')->getManager();
        $this->databaseTool = $this->client->getContainer()->get(DatabaseToolCollection::class)->get();
    }

    /**
     * Submit the action form (toggle, remove, execute, unlock) of the list page.
     */
    private function submitAction(string $action, int $id, array $query = []): Crawler
    {
        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $form = $crawler->filter(sprintf('form[action="/command-scheduler/action/%s/%d"]', $action, $id))->form();

        $uri = $form->getUri().($query ? '?'.http_build_query($query) : '');

        return $this->client->request('POST', $uri, $form->getPhpValues());
    }

    /**
     * Test list display.
     */
    public function testIndex(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $this->assertEquals(5, $crawler->filter('form[action^="/command-scheduler/action/toggle/"]')->count());
        $this->assertEquals(5, $crawler->filter('form[action^="/command-scheduler/action/toggle/"][method="post"] input[name="_token"]')->count());
    }

    /**
     * Test permanent deletion on command.
     */
    public function testRemove(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->submitAction('remove', 1);

        $this->assertEquals(4, $crawler->filter('form[action^="/command-scheduler/action/toggle/"]')->count());
    }

    /**
     * Test On/Off toggle on list.
     */
    public function testToggle(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        //toggle off
        $crawler = $this->submitAction('toggle', 1);
        $this->assertEquals(1, $crawler->filter(
            'form[action="/command-scheduler/action/toggle/1"] i[class="bi bi-power text-danger"]')
            ->count());

        //toggle on
        $crawler = $this->submitAction('toggle', 1);
        $this->assertEquals(0, $crawler->filter('form[action="/command-scheduler/action/toggle/1"] i[class="bi bi-power text-danger"]')->count());
    }

    /**
     * Test Execute now button on list.
     */
    public function testExecute(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        //call execute now button
        $this->submitAction('execute', 1);

        $this->assertStringContainsString('Command &quot;CommandTestOne&quot; will be executed during the next', $this->client->getResponse()->getContent());
    }

    /**
     * Test unlock button on list.
     */
    public function testUnlock(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        // One command is locked in fixture (2)
        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $this->assertEquals(1, $crawler->filter('form[action="/command-scheduler/action/unlock/2"]')->count());

        $crawler = $this->submitAction('unlock', 2);
        $this->assertEquals(0, $crawler->filter('form[action="/command-scheduler/action/unlock/2"]')->count());
    }

    /**
     * State-changing actions must not be reachable with GET (CSRF via links/images).
     */
    public function testActionsRejectGet(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        foreach (['toggle', 'remove', 'execute', 'unlock'] as $action) {
            $this->client->request('GET', '/command-scheduler/action/'.$action.'/1');
            $this->assertResponseStatusCodeSame(405, $action);
        }

        $this->assertNotNull($this->em->getRepository(ScheduledCommand::class)->find(1));
    }

    /**
     * POST without a valid CSRF token is rejected.
     */
    public function testActionsRequireValidCsrfToken(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        foreach (['toggle', 'remove', 'execute', 'unlock'] as $action) {
            $this->client->request('POST', '/command-scheduler/action/'.$action.'/1', ['_token' => 'invalid']);
            $this->assertResponseStatusCodeSame(403, $action);

            $this->client->request('POST', '/command-scheduler/action/'.$action.'/1');
            $this->assertResponseStatusCodeSame(403, $action);
        }

        $this->em->clear();
        $command = $this->em->getRepository(ScheduledCommand::class)->find(1);
        $this->assertNotNull($command);
        $this->assertFalse($command->isDisabled());
    }

    /**
     * Unknown id returns 404 instead of a 500.
     */
    public function testActionUnknownIdReturns404(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $token = $crawler->filter('form[action="/command-scheduler/action/toggle/1"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/command-scheduler/action/toggle/999', ['_token' => $token]);
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * A local referer is honored.
     */
    public function testRefererLocalPathIsFollowed(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $this->client->followRedirects(false);

        $this->submitAction('execute', 1, ['referer' => '/command-scheduler/detail/edit/1']);

        $this->assertResponseRedirects('http://localhost/command-scheduler/detail/edit/1');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function maliciousRefererProvider(): iterable
    {
        yield 'userinfo' => ['@evil.com/'];
        yield 'host suffix' => ['.evil.com/'];
        yield 'protocol relative' => ['//evil.com/'];
        yield 'backslash' => ['/\\evil.com/'];
        yield 'absolute url' => ['https://evil.com/'];
        yield 'crlf' => ["/foo\r\nLocation: https://evil.com"];
    }

    /**
     * Open redirect: anything that is not a plain local path falls back to the list.
     */
    #[DataProvider('maliciousRefererProvider')]
    public function testRefererOpenRedirectIsBlocked(string $referer): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $this->client->followRedirects(false);

        foreach (['execute' => 1, 'unlock' => 2] as $action => $id) {
            $this->submitAction($action, $id, ['referer' => $referer]);
            $this->assertResponseRedirects('/command-scheduler/list', null, $action);
        }
    }
}
