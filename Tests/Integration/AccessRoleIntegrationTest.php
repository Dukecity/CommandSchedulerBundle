<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Integration;

use App\Tests\App\AppKernelEasyAdmin;
use Dukecity\CommandSchedulerBundle\EventSubscriber\AccessRoleSubscriber;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Option "access_role" (ROLE_ADMIN in config_easyadmin.yml, which has security but no access_control rule).
 */
class AccessRoleIntegrationTest extends WebTestCase
{
    private KernelBrowser $client;

    protected static function getKernelClass(): string
    {
        return AppKernelEasyAdmin::class;
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->getContainer()->get(DatabaseToolCollection::class)->get()->loadFixtures([LoadScheduledCommandData::class]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedUrlProvider(): iterable
    {
        yield 'list' => ['/command-scheduler/list'];
        yield 'detail' => ['/command-scheduler/detail/edit/1'];
        yield 'new' => ['/command-scheduler/detail/edit'];
        yield 'history' => ['/command-scheduler/history/1'];
        yield 'api list (arguments of every command)' => ['/command-scheduler/api/list'];
        yield 'api console commands' => ['/command-scheduler/api/console_commands'];
        yield 'api v2 commands' => ['/command-scheduler/api/v2/commands'];
        yield 'api v2 console commands' => ['/command-scheduler/api/v2/console-commands'];
    }

    #[DataProvider('protectedUrlProvider')]
    public function testAnonymousIsAskedToLogIn(string $url): void
    {
        $this->client->request('GET', $url);

        // http_basic entry point of the firewall
        self::assertResponseStatusCodeSame(401);
    }

    #[DataProvider('protectedUrlProvider')]
    public function testUserWithoutTheRoleIsDenied(string $url): void
    {
        $this->client->loginUser(new InMemoryUser('user', 'user', ['ROLE_USER']));
        $this->client->request('GET', $url);

        self::assertResponseStatusCodeSame(403);
    }

    #[DataProvider('protectedUrlProvider')]
    public function testUserWithTheRoleIsAllowed(string $url): void
    {
        $this->client->loginUser(new InMemoryUser('admin', 'admin', ['ROLE_ADMIN']));
        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
    }

    /**
     * State-changing actions are denied before the CSRF check or any change.
     */
    public function testActionsAreDenied(): void
    {
        $this->client->loginUser(new InMemoryUser('user', 'user', ['ROLE_USER']));
        $this->client->request('POST', '/command-scheduler/action/remove/1', ['_token' => 'irrelevant']);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The monitor endpoint stays available to external uptime checks.
     */
    public function testMonitorEndpointIsExempt(): void
    {
        $this->client->request('GET', '/command-scheduler/monitor');

        // fixture 4 failed: 417, but no login required
        self::assertResponseStatusCodeSame(417);

        $this->client->request('GET', '/command-scheduler/api/v2/monitor');
        self::assertResponseStatusCodeSame(503);
    }

    /**
     * Without symfony/security-bundle the option must fail loudly instead of leaving the GUI open.
     */
    public function testRoleWithoutSecurityFails(): void
    {
        $controller = $this->client->getContainer()->get('test.service_container')->get(\Dukecity\CommandSchedulerBundle\Controller\ListController::class);
        $event = new ControllerEvent(self::$kernel, [$controller, 'indexAction'], new Request(), HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires symfony/security-bundle');

        new AccessRoleSubscriber('ROLE_ADMIN')->onKernelController($event);
    }
}
