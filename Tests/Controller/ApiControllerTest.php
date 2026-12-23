<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\OptimisticLockException;
use Dukecity\CommandSchedulerBundle\Controller\ApiController;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ApiControllerTest extends WebTestCase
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
     * Test list all command URL with should return json.
     */
    public function testConsoleCommands(): void
    {
        // List all available console commands
        $this->client->request('GET', '/command-scheduler/api/console_commands');
        self::assertResponseIsSuccessful();

        $jsonResponse = $this->client->getResponse()->getContent();
        $jsonArray = self::json($jsonResponse);

        $this->assertGreaterThanOrEqual(1, count($jsonArray));
        $this->assertArrayHasKey('about', $jsonArray);
        $this->assertSame('assets:install', $jsonArray['assets']['assets:install']);
        $this->assertSame('debug:autowiring', $jsonArray['debug']['debug:autowiring']);
    }

    /**
     * Test list all command URL with should return json.
     */
    public function testConsoleCommandsDetailsAll(): void
    {
        // List all available console commands
        $this->client->request('GET', '/command-scheduler/api/console_commands_details');
        self::assertResponseIsSuccessful();

        $jsonResponse = $this->client->getResponse()->getContent();
        $commands = self::json($jsonResponse);

        $this->assertArrayHasKey('about', $commands);
        $this->assertSame('about', $commands['about']['name']);

        $this->assertArrayHasKey('assets:install', $commands);
        $this->assertArrayHasKey('cache:clear', $commands);
    }

    /**
     * Test list all command URL with should return json.
     */
    public function testConsoleCommandsDetails(): void
    {
        // List all available console commands
        $this->client->request('GET', '/command-scheduler/api/console_commands_details/about,list,cache:clear,assets:install,app:unknown');
        self::assertResponseIsSuccessful();

        $jsonResponse = $this->client->getResponse()->getContent();
        $commands = self::json($jsonResponse);

        $this->assertArrayHasKey('about', $commands);
        $this->assertSame('about', $commands['about']['name']);

        $this->assertArrayHasKey('assets:install', $commands);
        $this->assertArrayHasKey('cache:clear', $commands);
    }

    /**
     * Test list all command URL with should return json.
     */
    public function testList(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        // List 4 Commands
        $this->client->request('GET', '/command-scheduler/api/list');
        self::assertResponseIsSuccessful();

        $jsonResponse = $this->client->getResponse()->getContent();
        $jsonArray = self::json($jsonResponse);
        $this->assertCount(5, $jsonArray);
        $this->assertSame('CommandTestOne', $jsonArray['CommandTestOne']['NAME']);
        $this->assertSame(['billing', 'nightly'], $jsonArray['CommandTestOne']['TAGS']);
        $this->assertSame([], $jsonArray['CommandTestTwo']['TAGS']);
    }

    /**
     * Test monitoring URL with json.
     */
    public function testMonitorWithErrors(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        // One command is locked in fixture (2), another have a -1 return code as lastReturn (4)
        $this->client->request('GET', '/command-scheduler/monitor');
        self::assertResponseStatusCodeSame(Response::HTTP_EXPECTATION_FAILED);

        // by default only the number of failed commands is returned, nothing about the commands themselves
        $jsonArray = self::json($this->client->getResponse());
        $this->assertSame(['FAILED' => 2], $jsonArray);
    }

    /**
     * With "monitor_endpoint_details" the failed commands are listed, still without arguments and log files.
     */
    public function testMonitorWithErrorsAndDetails(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $response = $this->monitor(monitorDetails: true);
        $this->assertSame(Response::HTTP_EXPECTATION_FAILED, $response->getStatusCode());

        // We expect 2 commands
        $jsonResponse = (string) $response->getContent();
        $jsonArray = self::json($jsonResponse);
        $this->assertCount(2, $jsonArray);

        // arguments and log files are not exposed by the monitor endpoint
        foreach ($jsonArray as $command) {
            $this->assertArrayHasKey('NAME', $command);
            $this->assertArrayHasKey('TAGS', $command);
            $this->assertArrayNotHasKey('ARGUMENTS', $command);
            $this->assertArrayNotHasKey('LOGFILE', $command);
        }
    }

    /**
     * A single failed command must already be reported (HTTP 417), not only two or more.
     */
    public function testMonitorWithSingleError(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        // only keep the failed command (4): unlock command 2
        $two = self::findCommand(2, $this->em);
        $two->setLocked(false);
        $this->em->flush();

        $this->client->request('GET', '/command-scheduler/monitor');
        self::assertResponseStatusCodeSame(Response::HTTP_EXPECTATION_FAILED);

        $jsonArray = self::json($this->client->getResponse());
        $this->assertSame(['FAILED' => 1], $jsonArray);
    }

    /**
     * Without "lock_timeout" (default: false) a command that is running (locked) is not a failure:
     * false must not be treated as a timeout of 0 seconds.
     */
    public function testMonitorWithoutLockTimeoutIgnoresRunningCommands(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        // command 2 is locked: it started a few seconds ago. Command 4 failed: make it successful
        $two = self::findCommand(2, $this->em);
        $two->setLastExecution(new \DateTimeImmutable('-5 seconds'));
        $four = self::findCommand(4, $this->em);
        $four->setLastReturnCode(0);
        $this->em->flush();

        $this->assertSame(Response::HTTP_OK, $this->monitor(lockTimeout: false)->getStatusCode());
    }

    /**
     * With "lock_timeout" a command locked for longer than the timeout is reported.
     */
    public function testMonitorReportsTimedOutLock(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $two = self::findCommand(2, $this->em);
        $two->setLastExecution(new \DateTimeImmutable('-10 minutes'));
        $four = self::findCommand(4, $this->em);
        $four->setLastReturnCode(0);
        $this->em->flush();

        $this->assertSame(Response::HTTP_EXPECTATION_FAILED, $this->monitor(lockTimeout: 300)->getStatusCode());
    }

    /**
     * The monitor endpoint of a controller configured with other options than config_test.yml.
     */
    private function monitor(int|false $lockTimeout = 300, bool $monitorDetails = false): JsonResponse
    {
        return new ApiController(
            self::service(ScheduledCommandStore::class),
            self::service(CommandParser::class),
            new NullLogger(),
            new SchedulerMonitor(self::service(ScheduledCommandStore::class), self::service(EventDispatcherInterface::class, 'event_dispatcher'), $lockTimeout),
            $monitorDetails,
        )->monitorAction();
    }

    /**
     * Test monitoring URL with json.
     */
    public function testMonitorWithoutErrors(): void
    {
        // DataFixtures create 4 records
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);

        $two = self::findCommand(2, $this->em);
        $four = self::findCommand(4, $this->em);
        $two->setLocked(false);
        $four->setLastReturnCode(0);

        try {
            $this->em->flush();
        } catch (OptimisticLockException|ORMException $e) {
        }

        // One command is locked in fixture (2), another have a -1 return code as lastReturn (4)
        $this->client->request('GET', '/command-scheduler/monitor');
        self::assertResponseIsSuccessful();

        $jsonResponse = $this->client->getResponse()->getContent();
        $jsonArray = self::json($jsonResponse);
        $this->assertCount(0, $jsonArray);
    }

    /**
     * Test translations.
     */
    public function testTranslateCronExpression(): void
    {
        $this->client->request('GET', '/command-scheduler/api/trans_cron_expression/* * * * */en');
        self::assertResponseIsSuccessful();

        $jsonResponse = $this->client->getResponse()->getContent();
        $jsonArray = self::json($jsonResponse);

        $this->assertSame(0, $jsonArray['status']);
        $this->assertSame('Every minute', $jsonArray['message']);
    }

    /**
     * Excluded namespaces (config_test.yml: "scheduler") must not be described by the API.
     */
    public function testConsoleCommandsDetailsRespectExcludedNamespaces(): void
    {
        $this->client->request('GET', '/command-scheduler/api/console_commands_details/about,scheduler:execute');
        self::assertResponseIsSuccessful();

        $commands = self::json($this->client->getResponse());
        $this->assertArrayHasKey('about', $commands);
        $this->assertArrayNotHasKey('scheduler:execute', $commands);

        // only excluded commands requested => nothing found
        $this->client->request('GET', '/command-scheduler/api/console_commands_details/scheduler:execute');
        self::assertResponseStatusCodeSame(417);

        $this->client->request('GET', '/command-scheduler/api/console_commands_details');
        $commands = self::json($this->client->getResponse());
        $this->assertArrayNotHasKey('scheduler:execute', $commands);
    }

    /**
     * Excluded commands (config_test.yml: "lint:yaml") are hidden from the API, the rest of the namespace is not.
     */
    public function testConsoleCommandsRespectExcludedCommands(): void
    {
        $this->client->request('GET', '/command-scheduler/api/console_commands');
        self::assertResponseIsSuccessful();
        $commands = self::json($this->client->getResponse());
        $this->assertArrayHasKey('lint', $commands);
        $this->assertArrayNotHasKey('lint:yaml', $commands['lint']);
        $this->assertArrayHasKey('lint:twig', $commands['lint']);

        $this->client->request('GET', '/command-scheduler/api/console_commands_details/about,lint:yaml');
        self::assertResponseIsSuccessful();
        $commands = self::json($this->client->getResponse());
        $this->assertArrayHasKey('about', $commands);
        $this->assertArrayNotHasKey('lint:yaml', $commands);

        $this->client->request('GET', '/command-scheduler/api/console_commands_details/lint:yaml');
        self::assertResponseStatusCodeSame(417);
    }

    public function testTranslateCronExpressionWithRegionalLocale(): void
    {
        foreach (['de', 'zh-TW'] as $lang) {
            $this->client->request('GET', '/command-scheduler/api/trans_cron_expression/* * * * */'.$lang);
            self::assertResponseIsSuccessful($lang);

            $jsonArray = self::json($this->client->getResponse());
            $this->assertSame(0, $jsonArray['status'], $lang);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function maliciousLangProvider(): iterable
    {
        yield 'parent directory' => ['..'];
        yield 'backslash traversal' => ['..%5C..%5C..%5Ctmp'];
        yield 'encoded slash traversal' => ['..%2F..%2Ftmp'];
        yield 'dot' => ['en.php'];
        yield 'null byte' => ['en%00'];
    }

    /**
     * The locale is part of an include path in the cron translator: only language codes reach the controller.
     */
    #[DataProvider('maliciousLangProvider')]
    public function testTranslateCronExpressionRejectsPathLikeLang(string $lang): void
    {
        $this->client->request('GET', '/command-scheduler/api/trans_cron_expression/* * * * */'.$lang);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Defense in depth, e.g. if the route is redefined without the requirement: fall back to english.
     */
    #[DataProvider('maliciousLangProvider')]
    public function testTranslateCronExpressionControllerFallsBackToEnglish(string $lang): void
    {
        $response = self::service(ApiController::class)->translateCronExpression('* * * * *', rawurldecode($lang));

        $jsonArray = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $jsonArray['status']);
        $this->assertSame('Every minute', $jsonArray['message']);
    }

    public function testTranslateInvalidCronExpression(): void
    {
        $this->client->request('GET', '/command-scheduler/api/trans_cron_expression/not-a-cron/en');
        self::assertResponseIsSuccessful();

        $jsonArray = self::json($this->client->getResponse());

        $this->assertSame(-1, $jsonArray['status']);
        $this->assertSame('Not a valid Cron-Expression', $jsonArray['message']);
    }

    /**
     * One command with an invalid schedule must not break the API list (it used to be a server error).
     */
    public function testListWithInvalidSchedule(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $this->em->getConnection()->executeStatement("UPDATE scheduled_command SET cron_expression = '0 0 30 2 *' WHERE id = 1");

        $this->client->request('GET', '/command-scheduler/api/list');
        self::assertResponseIsSuccessful();

        $jsonArray = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($jsonArray['CommandTestOne']['B_INVALID_SCHEDULE']);
        $this->assertNull($jsonArray['CommandTestOne']['DH_NEXT_EXECUTION']);
        $this->assertFalse($jsonArray['CommandTestFour']['B_INVALID_SCHEDULE']);
    }

    public function testConsoleCommandsFailure(): void
    {
        $loader = $this->createStub(CommandLoaderInterface::class);
        $loader->method('getNames')->willThrowException(new \RuntimeException('broken command'));

        $controller = new ApiController(
            self::service(ScheduledCommandStore::class),
            new CommandParser($loader, new CommandPolicy()),
            new NullLogger(),
            self::service(SchedulerMonitor::class),
        );
        $controller->setContainer(self::getContainer());
        $response = $controller->getConsoleCommands();

        $this->assertSame(Response::HTTP_EXPECTATION_FAILED, $response->getStatusCode());
        $this->assertSame([], self::json($response));
    }

    /**
     * A name that is not valid UTF-8 can't be encoded: the monitor still reports the failure (HTTP 417).
     */
    public function testMonitorDetailsThatCannotBeEncoded(): void
    {
        $this->databaseTool->loadFixtures([LoadScheduledCommandData::class]);
        $this->em->getConnection()->executeStatement("UPDATE scheduled_command SET name = CAST(X'FF' AS TEXT) WHERE id = 4");

        $response = $this->monitor(monitorDetails: true);

        $this->assertSame(Response::HTTP_EXPECTATION_FAILED, $response->getStatusCode());
        $this->assertSame([], self::json($response));
    }

    public function testTranslateCronExpressionIntoAnUnknownLanguage(): void
    {
        $this->client->request('GET', '/command-scheduler/api/trans_cron_expression/* * * * */xx');
        self::assertResponseIsSuccessful();

        $this->assertSame(['status' => -2, 'message' => 'Could not translate Cron-Expression'], self::json($this->client->getResponse()));
    }
}
