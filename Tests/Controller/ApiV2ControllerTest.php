<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Controller\ApiV2Controller;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiV2ControllerTest extends WebTestCase
{
    use TypedTestHelpers;

    private const string BASE = '/command-scheduler/api/v2';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::entityManager();
        self::databaseTool()->loadFixtures([LoadScheduledCommandData::class]);
    }

    /**
     * @return array<mixed>
     */
    private function get(string $path, int $expectedStatus = Response::HTTP_OK): array
    {
        $this->client->request('GET', self::BASE.$path);
        $response = $this->client->getResponse();

        $this->assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getContent());

        return self::json($response);
    }

    /**
     * RFC 9457 problem details.
     */
    private function assertProblem(string $path, int $status, string $detail): void
    {
        $problem = $this->get($path, $status);

        $this->assertSame('application/problem+json', $this->client->getResponse()->headers->get('Content-Type'));
        $this->assertSame($status, $problem['status']);
        $this->assertSame(Response::$statusTexts[$status], $problem['title']);
        $this->assertStringContainsString($detail, self::asString($problem['detail']));
    }

    public function testListCommands(): void
    {
        $data = $this->get('/commands')['data'];
        $this->assertIsList($data, 'a list, not keyed by name');
        $data = self::asRows($data);

        $this->assertCount(5, $data);

        $one = $data[(int) array_search('CommandTestOne', array_column($data, 'name'), true)];
        $this->assertSame([
            'id', 'name', 'command', 'arguments', 'cron_expression', 'priority', 'enabled', 'locked',
            'execute_immediately', 'last_execution', 'last_return_code', 'next_execution', 'invalid_schedule', 'log_file', 'timeout', 'catch_up', 'retries', 'retry_delay', 'retry_count', 'retry_at', 'defined_in_code', 'tags', 'notes',
        ], array_keys($one));
        $this->assertSame('debug:container', $one['command']);
        $this->assertSame('--help', $one['arguments']);
        $this->assertTrue($one['enabled']);
        $this->assertSame(['billing', 'nightly'], $one['tags']);
        // ISO 8601, not a serialized DateTime object
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, self::asString($one['last_execution'])));
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, self::asString($one['next_execution'])));
        $this->assertArrayNotHasKey('ping_back_url', $one);
    }

    public function testListCommandsByTag(): void
    {
        $names = array_column(self::asRows($this->get('/commands?tag=nightly')['data']), 'name');

        sort($names);
        $this->assertSame(['CommandTestOne', 'CommandTestThree'], $names);
        $this->assertSame([], $this->get('/commands?tag=unknown')['data']);
    }

    public function testGetCommand(): void
    {
        $data = $this->get('/commands/2')['data'];

        $this->assertSame(2, $data['id']);
        $this->assertSame('CommandTestTwo', $data['name']);
        $this->assertTrue($data['locked']);
        $this->assertFalse($data['invalid_schedule']);
    }

    /**
     * next_execution is null for disabled, locked and invalid commands alike: invalid_schedule tells them apart.
     */
    public function testInvalidSchedule(): void
    {
        self::findCommand(1, $this->em)->setCronExpression('0 0 30 2 *');
        $this->em->flush();

        $data = $this->get('/commands/1')['data'];

        $this->assertTrue($data['invalid_schedule']);
        $this->assertNull($data['next_execution']);
    }

    public function testUnknownCommand(): void
    {
        $this->assertProblem('/commands/999', Response::HTTP_NOT_FOUND, 'Scheduled command 999 not found.');
    }

    public function testExecutions(): void
    {
        $execution = self::service(CommandSchedulerExecution::class);
        $execution->execute(self::findCommand(1, $this->em), 'test');
        $execution->execute(self::findCommand(1, $this->em), 'test');

        $data = self::asRows($this->get('/commands/1/executions')['data']);

        $this->assertCount(2, $data);
        $this->assertGreaterThan($data[1]['id'], $data[0]['id'], 'newest first');
        $this->assertSame('succeeded', $data[0]['status']);
        $this->assertSame(0, $data[0]['return_code']);
        $this->assertStringStartsWith('…', self::asString($data[0]['output']));
        $this->assertTrue(\is_float($data[0]['duration']) || \is_int($data[0]['duration']), 'duration is a number');
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, self::asString($data[0]['started_at'])));

        $this->assertCount(1, $this->get('/commands/1/executions?limit=1')['data']);
        $this->assertSame([], $this->get('/commands/2/executions')['data']);
    }

    #[DataProvider('provideInvalidLimits')]
    public function testExecutionsRejectInvalidLimit(string $limit): void
    {
        $this->assertProblem('/commands/1/executions?limit='.$limit, Response::HTTP_BAD_REQUEST, '"limit" must be a number from 1 to 500.');
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideInvalidLimits(): iterable
    {
        yield ['0'];
        yield ['501'];
        yield ['-1'];
        yield ['abc'];
    }

    public function testExecutionsOfUnknownCommand(): void
    {
        $this->assertProblem('/commands/999/executions', Response::HTTP_NOT_FOUND, 'Scheduled command 999 not found.');
    }

    public function testExecutionsWithDisabledHistory(): void
    {
        $response = $this->controller(withHistory: false)->listExecutions(1, new Request());

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertStringContainsString('execution history is disabled', (string) $response->getContent());
    }

    public function testMonitorWithErrors(): void
    {
        $data = $this->get('/monitor', Response::HTTP_SERVICE_UNAVAILABLE);

        $this->assertSame(['status', 'failed', 'checked_at'], array_keys($data));
        $this->assertSame('failed', $data['status']);
        $this->assertSame(2, $data['failed']);
        $this->assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * A single failed command must already be reported, not only two or more.
     */
    public function testMonitorWithSingleError(): void
    {
        self::findCommand(2, $this->em)->setLocked(false);
        $this->em->flush();

        $this->assertSame(1, $this->get('/monitor', Response::HTTP_SERVICE_UNAVAILABLE)['failed']);
    }

    public function testMonitorWithDetails(): void
    {
        // fixture 1 succeeded, but its schedule never matches: it would never run again
        self::findCommand(1, $this->em)->setCronExpression('0 0 30 2 *');
        $this->em->flush();

        $response = $this->controller(monitorDetails: true)->monitor();
        $data = self::json($response);
        $commands = self::asRows($data['commands']);

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $reasons = array_column($commands, 'reason', 'name');
        ksort($reasons);
        // fixture 2: lock older than lock_timeout, fixture 4: return code -1
        $this->assertSame(['CommandTestFour' => 'failed', 'CommandTestOne' => 'invalid_schedule', 'CommandTestTwo' => 'lock_timeout'], $reasons);

        foreach ($commands as $command) {
            $this->assertArrayNotHasKey('arguments', $command);
            $this->assertArrayNotHasKey('log_file', $command);
        }
    }

    public function testMonitorWithoutErrors(): void
    {
        $this->em->createQuery('UPDATE '.ScheduledCommand::class.' c SET c.locked = false, c.lastReturnCode = 0')->execute();

        $data = $this->get('/monitor');

        $this->assertSame('ok', $data['status']);
        $this->assertSame(0, $data['failed']);
    }

    public function testConsoleCommands(): void
    {
        $data = self::asArray($this->get('/console-commands')['data']);
        $assets = self::asArray($data['assets']);

        $this->assertContains('assets:install', $assets);
        $this->assertSame(array_values($assets), $assets, 'lists, not maps');
        // excluded by the test configuration
        $this->assertArrayNotHasKey('scheduler', $data);
        $this->assertNotContains('lint:yaml', self::asArray($data['lint'] ?? []));
    }

    public function testConsoleCommandDetails(): void
    {
        $data = self::asArray($this->get('/console-commands/details?names=about,lint:yaml,scheduler:list,nope')['data']);

        $this->assertSame(['about'], array_keys($data));
        $this->assertSame('about', $data['about']['name']);

        $this->assertArrayHasKey('assets:install', $this->get('/console-commands/details')['data']);
    }

    public function testConsoleCommandDetailsOfOnlyExcludedCommands(): void
    {
        $this->assertProblem('/console-commands/details?names=scheduler:list', Response::HTTP_NOT_FOUND, 'None of the console commands');
    }

    public function testTranslateCronExpression(): void
    {
        $data = $this->get('/cron-expressions/translate?expression='.rawurlencode('0 * * * *'))['data'];
        $this->assertSame(['expression' => '0 * * * *', 'lang' => 'en', 'description' => 'Once an hour'], $data);

        $data = $this->get('/cron-expressions/translate?lang=de&expression='.rawurlencode('0 * * * *'))['data'];
        $this->assertSame('de', $data['lang']);
        $this->assertNotSame('Once an hour', $data['description']);
    }

    public function testTranslateInvalidCronExpression(): void
    {
        $this->assertProblem('/cron-expressions/translate?expression=nope', Response::HTTP_UNPROCESSABLE_ENTITY, 'not a valid cron expression');
        $this->assertProblem('/cron-expressions/translate', Response::HTTP_BAD_REQUEST, '"expression" is required.');
        $this->assertProblem('/cron-expressions/translate?expression=@daily&lang=../../etc', Response::HTTP_BAD_REQUEST, '"lang" must be a language code');
    }

    /**
     * The language is part of an include path in the cron translator: only language codes may reach it.
     */
    #[DataProvider('provideMaliciousLanguages')]
    public function testTranslateCronExpressionRejectsPathLikeLang(string $lang): void
    {
        $this->assertProblem('/cron-expressions/translate?expression=@daily&lang='.$lang, Response::HTTP_BAD_REQUEST, '"lang" must be a language code');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideMaliciousLanguages(): iterable
    {
        yield 'parent directory' => ['..'];
        yield 'backslash traversal' => ['..%5C..%5C..%5Ctmp'];
        yield 'encoded slash traversal' => ['..%2F..%2Ftmp'];
        yield 'dot' => ['en.php'];
        yield 'null byte' => ['en%00'];
        yield 'trailing newline' => ['en%0A'];
    }

    /**
     * "lang" in the response is the language of the description.
     */
    #[DataProvider('provideRegionalLocales')]
    public function testTranslateCronExpressionWithRegionalLocale(string $lang, string $expectedLang, string $expectedDescription): void
    {
        $data = $this->get('/cron-expressions/translate?expression='.rawurlencode('* * * * *').'&lang='.$lang)['data'];

        $this->assertSame(['expression' => '* * * * *', 'lang' => $expectedLang, 'description' => $expectedDescription], $data);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideRegionalLocales(): iterable
    {
        yield 'own translation' => ['zh-TW', 'zh-TW', '每分鐘'];
        yield 'own translation, underscore' => ['zh_TW', 'zh-TW', '每分鐘'];
        yield 'falls back to the language' => ['pt_BR', 'pt', 'Todos os minutos'];
        yield 'falls back to the language, hyphen' => ['de-AT', 'de', 'Jede Minute'];
    }

    public function testOnlyGetIsAllowed(): void
    {
        foreach (['/commands', '/commands/1', '/commands/1/executions', '/monitor', '/console-commands', '/console-commands/details', '/cron-expressions/translate'] as $path) {
            $this->client->request('POST', self::BASE.$path);
            $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    private function controller(bool $withHistory = true, bool $monitorDetails = false, ?CommandParser $parser = null): ApiV2Controller
    {
        $store = self::service(ScheduledCommandStore::class);

        return new ApiV2Controller(
            $store,
            $parser ?? self::service(CommandParser::class),
            new NullLogger(),
            new SchedulerMonitor($store, self::service(EventDispatcherInterface::class, 'event_dispatcher'), 300),
            $withHistory ? self::service(ExecutionHistory::class) : null,
            $monitorDetails,
        );
    }

    public function testConsoleCommandDetailsFailure(): void
    {
        $loader = $this->createStub(CommandLoaderInterface::class);
        $loader->method('getNames')->willThrowException(new \RuntimeException('secret reason'));

        $response = $this->controller(parser: new CommandParser($loader, new CommandPolicy()))->consoleCommandDetails(new Request());

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertSame('The console command details could not be read.', self::json($response)['detail'], 'the reason is only logged');
    }

    public function testTranslateCronExpressionIntoAnUnknownLanguage(): void
    {
        $this->assertProblem('/cron-expressions/translate?lang=xx&expression=@daily', Response::HTTP_UNPROCESSABLE_ENTITY, 'could not be translated');
    }
}
