<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Controller;

use Doctrine\ORM\EntityManager;
use Dukecity\CommandSchedulerBundle\Controller\ApiController;
use Dukecity\CommandSchedulerBundle\Controller\ApiV2Controller;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiV2ControllerTest extends WebTestCase
{
    private const string BASE = '/command-scheduler/api/v2';

    private KernelBrowser $client;
    private EntityManager $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = static::$kernel->getContainer()->get('doctrine')->getManager();
        $this->client->getContainer()->get(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);
    }

    /**
     * @return array<mixed>
     */
    private function get(string $path, int $expectedStatus = Response::HTTP_OK): array
    {
        $this->client->request('GET', self::BASE.$path);
        $response = $this->client->getResponse();

        $this->assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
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
        $this->assertStringContainsString($detail, $problem['detail']);
    }

    public function testListCommands(): void
    {
        $data = $this->get('/commands')['data'];

        $this->assertCount(5, $data);
        $this->assertSame(array_keys($data), range(0, 4), 'a list, not keyed by name');

        $one = $data[array_search('CommandTestOne', array_column($data, 'name'), true)];
        $this->assertSame([
            'id', 'name', 'command', 'arguments', 'cron_expression', 'priority', 'enabled', 'locked',
            'execute_immediately', 'last_execution', 'last_return_code', 'next_execution', 'invalid_schedule', 'log_file', 'tags', 'notes',
        ], array_keys($one));
        $this->assertSame('debug:container', $one['command']);
        $this->assertSame('--help', $one['arguments']);
        $this->assertTrue($one['enabled']);
        $this->assertSame(['billing', 'nightly'], $one['tags']);
        // ISO 8601, not a serialized DateTime object
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $one['last_execution']));
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $one['next_execution']));
        $this->assertArrayNotHasKey('ping_back_url', $one);
    }

    public function testListCommandsByTag(): void
    {
        $names = array_column($this->get('/commands?tag=nightly')['data'], 'name');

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
        $this->em->find(ScheduledCommand::class, 1)->setCronExpression('0 0 30 2 *');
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
        $execution = $this->client->getContainer()->get('test.service_container')->get(CommandSchedulerExecution::class);
        $execution->execute($this->em->find(ScheduledCommand::class, 1), 'test');
        $execution->execute($this->em->find(ScheduledCommand::class, 1), 'test');

        $data = $this->get('/commands/1/executions')['data'];

        $this->assertCount(2, $data);
        $this->assertGreaterThan($data[1]['id'], $data[0]['id'], 'newest first');
        $this->assertSame('succeeded', $data[0]['status']);
        $this->assertSame(0, $data[0]['return_code']);
        $this->assertIsFloat($data[0]['duration'] + 0.0);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $data[0]['started_at']));

        $this->assertCount(1, $this->get('/commands/1/executions?limit=1')['data']);
        $this->assertSame([], $this->get('/commands/2/executions')['data']);
    }

    #[DataProvider('provideInvalidLimits')]
    public function testExecutionsRejectInvalidLimit(string $limit): void
    {
        $this->assertProblem('/commands/1/executions?limit='.$limit, Response::HTTP_BAD_REQUEST, '"limit" must be a number from 1 to 500.');
    }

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

    public function testMonitorWithDetails(): void
    {
        // fixture 1 succeeded, but its schedule never matches: it would never run again
        $this->em->find(ScheduledCommand::class, 1)->setCronExpression('0 0 30 2 *');
        $this->em->flush();

        $response = $this->controller(monitorDetails: true)->monitor();
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $reasons = array_column($data['commands'], 'reason', 'name');
        ksort($reasons);
        // fixture 2: lock older than lock_timeout, fixture 4: return code -1
        $this->assertSame(['CommandTestFour' => 'failed', 'CommandTestOne' => 'invalid_schedule', 'CommandTestTwo' => 'lock_timeout'], $reasons);

        foreach ($data['commands'] as $command) {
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
        $data = $this->get('/console-commands')['data'];

        $this->assertContains('assets:install', $data['assets']);
        $this->assertSame(array_values($data['assets']), $data['assets'], 'lists, not maps');
        // excluded by the test configuration
        $this->assertArrayNotHasKey('scheduler', $data);
        $this->assertNotContains('lint:yaml', $data['lint'] ?? []);
    }

    public function testConsoleCommandDetails(): void
    {
        $data = $this->get('/console-commands/details?names=about,lint:yaml,scheduler:list,nope')['data'];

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

    public function testOnlyGetIsAllowed(): void
    {
        foreach (['/commands', '/commands/1', '/commands/1/executions', '/monitor', '/console-commands', '/console-commands/details', '/cron-expressions/translate'] as $path) {
            $this->client->request('POST', self::BASE.$path);
            $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    public function testV1ResponsesAreDeprecated(): void
    {
        $this->client->request('GET', '/command-scheduler/api/list');

        $headers = $this->client->getResponse()->headers;
        $this->assertSame(ApiController::DEPRECATION, $headers->get('Deprecation'));
        $this->assertSame('</command-scheduler/api/v2/commands>; rel="successor-version"', $headers->get('Link'));

        $this->client->request('GET', '/command-scheduler/monitor');
        $this->assertSame('</command-scheduler/api/v2/monitor>; rel="successor-version"', $this->client->getResponse()->headers->get('Link'));
    }

    private function controller(bool $withHistory = true, bool $monitorDetails = false): ApiV2Controller
    {
        $container = self::getContainer();
        $store = $container->get(ScheduledCommandStore::class);

        return new ApiV2Controller(
            $store,
            $container->get(CommandParser::class),
            new NullLogger(),
            new SchedulerMonitor($store, $container->get('event_dispatcher'), 300),
            $withHistory ? $container->get(ExecutionHistory::class) : null,
            $monitorDetails,
        );
    }
}
