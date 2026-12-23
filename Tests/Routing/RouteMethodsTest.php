<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Routing;

use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Every route of the bundle names its HTTP methods: pages and API endpoints that only read are GET/HEAD, state
 * changes are POST (with a CSRF token), the edit form takes GET and POST.
 */
class RouteMethodsTest extends WebTestCase
{
    private const array FORM_ROUTES = [
        'dukecity_command_scheduler_detail_edit',
        'dukecity_command_scheduler_detail_new',
    ];

    private const array ACTION_ROUTES = [
        'dukecity_command_scheduler_action_toggle',
        'dukecity_command_scheduler_action_remove',
        'dukecity_command_scheduler_action_execute',
        'dukecity_command_scheduler_action_unlock',
    ];

    public function testEveryRouteHasExplicitMethods(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        \assert($router instanceof RouterInterface);

        $routes = 0;
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            if (!str_starts_with($name, 'dukecity_command_scheduler_')) {
                continue;
            }
            ++$routes;

            $expected = match (true) {
                \in_array($name, self::FORM_ROUTES, true) => ['GET', 'HEAD', 'POST'],
                \in_array($name, self::ACTION_ROUTES, true) => ['POST'],
                default => ['GET', 'HEAD'],
            };

            $this->assertSame($expected, $route->getMethods(), $name);
        }

        $this->assertGreaterThanOrEqual(20, $routes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readOnlyUris(): iterable
    {
        yield 'list' => ['/command-scheduler/list'];
        yield 'history' => ['/command-scheduler/history/1'];
        yield 'monitor' => ['/command-scheduler/monitor'];
        yield 'api v1 list' => ['/command-scheduler/api/list'];
        yield 'api v1 console commands' => ['/command-scheduler/api/console_commands'];
        yield 'api v1 console command details' => ['/command-scheduler/api/console_commands_details/all'];
        yield 'api v1 cron translation' => ['/command-scheduler/api/trans_cron_expression/@daily/en'];
        yield 'api v2 commands' => ['/command-scheduler/api/v2/commands'];
        yield 'api v2 monitor' => ['/command-scheduler/api/v2/monitor'];
    }

    #[DataProvider('readOnlyUris')]
    public function testReadOnlyRoutesRejectOtherMethods(string $uri): void
    {
        $client = self::createClient();
        $client->getContainer()->get(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $client->request($method, $uri);
            $this->assertResponseStatusCodeSame(405, $method.' '.$uri);
            $this->assertSame('GET, HEAD', $client->getResponse()->headers->get('Allow'), $method.' '.$uri);
        }

        $client->request('HEAD', $uri);
        $this->assertNotSame(405, $client->getResponse()->getStatusCode(), 'HEAD '.$uri);
    }

    public function testEditFormRejectsOtherMethods(): void
    {
        $client = self::createClient();
        $client->getContainer()->get(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);

        foreach (['/command-scheduler/detail/edit', '/command-scheduler/detail/edit/1'] as $uri) {
            foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
                $client->request($method, $uri);
                $this->assertResponseStatusCodeSame(405, $method.' '.$uri);
            }
            $client->request('GET', $uri);
            $this->assertResponseIsSuccessful('GET '.$uri);
        }
    }
}
