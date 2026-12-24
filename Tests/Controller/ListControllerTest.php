<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\DependencyInjection\Configuration;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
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
    use TypedTestHelpers;

    protected AbstractDatabaseTool $databaseTool;
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    /**
     * {@inheritdoc}
     */
    public function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects();

        $this->em = self::entityManager();
        $this->databaseTool = self::databaseTool();
    }

    /**
     * Submit the action form (toggle, remove, execute, unlock) of the list page.
     */
    /**
     * @param array<string, string> $query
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
        $this->assertCount(5, $crawler->filter('form[action^="/command-scheduler/action/toggle/"]'));
        $this->assertCount(5, $crawler->filter('form[action^="/command-scheduler/action/toggle/"][method="post"] input[name="_token"]'));
    }

    /**
     * Ping back URLs usually contain a secret token: hidden columns are part of the page and of the CSV export.
     */
    public function testPingBackUrlsAreRedacted(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $command = $this->em->find(ScheduledCommand::class, 1);
        $this->assertNotNull($command);
        $command->setPingBackUrl('https://hc-ping.com/s3cret-token')->setPingBackFailedUrl('https://example.com/?token=s3cret-token');
        $this->em->flush();

        $this->client->request('GET', '/command-scheduler/list');

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('https://hc-ping.com/***', $content);
        $this->assertStringContainsString('https://example.com/***', $content);
        $this->assertStringNotContainsString('s3cret-token', $content);
    }

    /**
     * The list has state-changing buttons: other sites must not frame it (clickjacking).
     */
    public function testListCannotBeFramedByOtherSites(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $this->client->request('GET', '/command-scheduler/list');

        self::assertResponseHeaderSame('X-Frame-Options', 'SAMEORIGIN');
        self::assertResponseHeaderSame('Content-Security-Policy', Configuration::DEFAULT_CONTENT_SECURITY_POLICY);
    }

    /**
     * Tags column and the tag filter (distinct, sorted tags of all commands).
     */
    public function testTags(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/list');

        $this->assertCount(1, $crawler->filter('thead th:contains("Tags")'));
        $first = $crawler->filter('td.tags')->first();
        $this->assertSame(['billing', 'nightly'], $first->filter('span.badge')->each(static fn ($node) => $node->text()));
        $this->assertSame(['billing', 'nightly'], json_decode((string) $first->attr('data-tags'), true, 512, JSON_THROW_ON_ERROR));

        $options = $crawler->filter('#duketown-cronjobs-tag-filter option')->each(static fn ($node) => $node->attr('value'));
        $this->assertSame(['', 'billing', 'nightly'], $options);
    }

    public function testTagFilterHiddenWithoutTags(): void
    {
        $this->databaseTool->loadFixtures([]);

        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $this->assertCount(0, $crawler->filter('#duketown-cronjobs-tag-filter'));
    }

    /**
     * Test permanent deletion on command.
     */
    public function testRemove(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->submitAction('remove', 1);

        $this->assertCount(4, $crawler->filter('form[action^="/command-scheduler/action/toggle/"]'));
    }

    /**
     * Test On/Off toggle on list.
     */
    public function testToggle(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        // toggle off
        $crawler = $this->submitAction('toggle', 1);
        $this->assertEquals(1, $crawler->filter(
            'form[action="/command-scheduler/action/toggle/1"] i[class="bi bi-power text-danger"]')
            ->count());

        // toggle on
        $crawler = $this->submitAction('toggle', 1);
        $this->assertCount(0, $crawler->filter('form[action="/command-scheduler/action/toggle/1"] i[class="bi bi-power text-danger"]'));
    }

    /**
     * Test Execute now button on list.
     */
    public function testExecute(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        // call execute now button
        $this->submitAction('execute', 1);

        $this->assertStringContainsString('Command &quot;CommandTestOne&quot; will be executed during the next', (string) $this->client->getResponse()->getContent());
    }

    /**
     * A disabled command is not run: the flag would stay and run it as soon as somebody enables it.
     */
    public function testExecuteOfADisabledCommandIsRefused(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        // fixture 3 is disabled: no execute button
        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $this->assertCount(0, $crawler->filter('form[action="/command-scheduler/action/execute/3"]'));
        $this->assertCount(1, $crawler->filter('form[action="/command-scheduler/action/execute/1"]'));

        // a crafted request (or a page opened before the command was disabled)
        $token = $crawler->filter('form[action="/command-scheduler/action/execute/1"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/command-scheduler/action/execute/3', ['_token' => $token]);

        $this->assertStringContainsString('Command &quot;CommandTestThree&quot; is disabled', (string) $this->client->getResponse()->getContent());
        $em = self::entityManager();
        $em->clear();
        $this->assertFalse(self::findCommand(3, $em)->isExecuteImmediately());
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
        $this->assertCount(1, $crawler->filter('form[action="/command-scheduler/action/unlock/2"]'));

        $crawler = $this->submitAction('unlock', 2);
        $this->assertCount(0, $crawler->filter('form[action="/command-scheduler/action/unlock/2"]'));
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
        $command = self::findCommand(1, $this->em);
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

        $this->assertResponseRedirects('/command-scheduler/detail/edit/1');
        $this->assertSame('/command-scheduler/detail/edit/1', $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * The redirect target is relative: a spoofed Host header cannot turn it into an external redirect.
     */
    public function testRefererIgnoresSpoofedHostHeader(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $this->client->followRedirects(false);
        $this->client->setServerParameter('HTTP_HOST', 'evil.com');

        $this->submitAction('execute', 1, ['referer' => '/command-scheduler/list']);

        $this->assertSame('/command-scheduler/list', $this->client->getResponse()->headers->get('Location'));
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

    /**
     * Every row has its action buttons as POST forms with the same non-empty CSRF token and a submit button.
     */
    public function testActionButtonsMarkup(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $crawler = $this->client->request('GET', '/command-scheduler/list');

        $forms = $crawler->filter('form[action^="/command-scheduler/action/"]');
        // 5 commands x (toggle, remove, execute) - execute of the disabled command 3 + unlock for the locked command 2
        $this->assertCount(15, $forms);

        $tokens = [];
        $forms->each(function (Crawler $form) use (&$tokens): void {
            $this->assertSame('post', $form->attr('method'));
            $this->assertCount(1, $form->filter('input[type="hidden"][name="_token"]'));
            $tokens[] = $form->filter('input[name="_token"]')->attr('value');

            $button = $form->filter('button[type="submit"]');
            $this->assertCount(1, $button, (string) $form->attr('action'));
            $this->assertCount(1, $button->filter('i[title]'), 'icon with a title (tooltip) inside the button');
        });

        $this->assertNotEmpty($tokens[0]);
        $this->assertCount(1, array_unique($tokens), 'one CSRF token for all actions');
    }

    /**
     * The confirm dialogs (js/confirm.js) show the confirmation questions (not the button labels).
     */
    public function testConfirmDialogs(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $crawler = $this->client->request('GET', '/command-scheduler/list');

        $message = static fn (string $action, int $id): ?string => $crawler
            ->filter(sprintf('form[action="/command-scheduler/action/%s/%d"]', $action, $id))
            ->attr('data-confirm');

        $this->assertSame('Permanently delete this task?', $message('remove', 1));
        $this->assertSame('Force an execution of this task?', $message('execute', 1));
        $this->assertSame('The task may be running. Are you sure you want to unlock it?', $message('unlock', 2));
        // disabling an active command asks, enabling a disabled one (fixture 3) doesn't
        $this->assertSame('The task may be running. Are you sure you want to disable it?', $message('toggle', 1));
        $this->assertNull($message('toggle', 3));
    }

    /**
     * Translations containing quotes end up unchanged in the confirm question (an attribute, no JavaScript string).
     */
    public function testConfirmDialogsKeepQuotes(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        // French: "Le traitement est peut-être en cours d'exécution. ..."
        $crawler = $this->client->request('GET', '/command-scheduler/list', [], [], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);

        $confirm = (string) $crawler->filter('form[action="/command-scheduler/action/unlock/2"]')->attr('data-confirm');

        $this->assertStringContainsString("en cours d'exécution", $confirm);
        $this->assertStringContainsString('d&#039;exécution', (string) $this->client->getResponse()->getContent(), 'apostrophe is HTML escaped');
    }

    /**
     * The tooltip of the cron expression is in the language of the user (pt_BR: cron-translator only knows "pt").
     */
    #[DataProvider('cronTooltips')]
    public function testCronTooltipIsTranslated(string $acceptLanguage, string $expected): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $command = self::entityManager()->find(ScheduledCommand::class, 1);
        $this->assertNotNull($command);
        $command->setCronExpression('* * * * *');
        self::entityManager()->flush();

        $crawler = $this->client->request('GET', '/command-scheduler/list', server: ['HTTP_ACCEPT_LANGUAGE' => $acceptLanguage]);

        $this->assertGreaterThan(0, $crawler->filter(sprintf('td span[title="%s"]', $expected))->count());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cronTooltips(): iterable
    {
        yield 'en' => ['en', 'Every minute'];
        yield 'de' => ['de', 'Jede Minute'];
        yield 'pt_BR' => ['pt-BR', 'Todos os minutos'];
    }

    /**
     * No inline script, event handler or style attribute: the GUI works with a Content-Security-Policy without
     * 'unsafe-inline' for script-src and style-src.
     */
    #[DataProvider('guiPages')]
    public function testPagesWorkWithoutUnsafeInline(string $uri): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        self::service(CommandSchedulerExecution::class)->execute(self::findCommand(1, $this->em), 'test');

        $crawler = $this->client->request('GET', $uri);

        $this->assertResponseIsSuccessful();
        $this->assertGreaterThan(0, $crawler->filter('script[src]')->count());
        $this->assertCount(0, $crawler->filter('script:not([src])'), 'inline script');
        $this->assertCount(0, $crawler->filter('style'), 'inline style element');
        $this->assertCount(0, $crawler->filter('[style]'), 'style attribute');
        $document = $crawler->getNode(0)?->ownerDocument;
        $this->assertInstanceOf(\DOMDocument::class, $document);
        $this->assertCount(0, new \DOMXPath($document)->query('//@*[starts-with(name(), "on")]') ?: [], 'event handler attribute');
        $this->assertStringNotContainsString('javascript:', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function guiPages(): iterable
    {
        yield 'list' => ['/command-scheduler/list'];
        yield 'new' => ['/command-scheduler/detail/edit'];
        yield 'edit' => ['/command-scheduler/detail/edit/1'];
        yield 'history' => ['/command-scheduler/history/1'];
    }

    public function testHistoryPage(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $execution = self::service(CommandSchedulerExecution::class);
        $execution->execute(self::findCommand(1, $this->em), 'test');

        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $this->assertCount(5, $crawler->filter('a[href^="/command-scheduler/history/"]'));

        $crawler = $this->client->request('GET', '/command-scheduler/history/1');

        $this->assertResponseIsSuccessful();
        $this->assertSame('SAMEORIGIN', $this->client->getResponse()->headers->get('X-Frame-Options'));
        $this->assertStringContainsString('CommandTestOne', $crawler->filter('.card-header')->text());
        $this->assertCount(1, $crawler->filter('#duketown-history tbody tr'));
        $this->assertSame('succeeded', $crawler->filter('#duketown-history tbody tr .badge')->text());
        $this->assertSame('Output', $crawler->filter('.duketown-history-output summary')->text());
        $this->assertStringStartsWith('…', $crawler->filter('.duketown-history-output pre')->text());
    }

    public function testHistoryPageWithoutExecutions(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $crawler = $this->client->request('GET', '/command-scheduler/history/2');

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('#duketown-history'));
        $this->assertStringContainsString('No executions recorded yet.', $crawler->text());
    }

    public function testHistoryPageOfUnknownCommandReturns404(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $this->client->request('GET', '/command-scheduler/history/999');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testHistoryPageRejectsPost(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $this->client->request('POST', '/command-scheduler/history/1');

        $this->assertResponseStatusCodeSame(405);
    }

    /**
     * One command with an invalid schedule must not break the list (it used to be a server error).
     */
    public function testInvalidScheduleIsShownInsteadOfAnError(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $this->em->getConnection()->executeStatement("UPDATE scheduled_command SET cron_expression = '0 0 30 2 *' WHERE id = 1");

        $crawler = $this->client->request('GET', '/command-scheduler/list');

        self::assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('.badge.bg-danger:contains("Invalid schedule")'));
    }
}
