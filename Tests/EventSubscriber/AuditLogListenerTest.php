<?php

namespace Dukecity\CommandSchedulerBundle\Tests\EventSubscriber;

use App\Tests\App\AppKernelEasyAdmin;
use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\EventSubscriber\AuditLogListener;
use Dukecity\CommandSchedulerBundle\Fixtures\ORM\LoadScheduledCommandData;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * In the EasyAdmin test application: the one with symfony/security-bundle.
 */
class AuditLogListenerTest extends WebTestCase
{
    use TypedTestHelpers;

    private const array EVENTS = ['preFlush', 'postPersist', 'postUpdate', 'postRemove', 'postFlush'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    /** @var AbstractLogger&object{records: list<array<mixed>>} */
    private AbstractLogger $logger;

    protected static function getKernelClass(): string
    {
        return AppKernelEasyAdmin::class;
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // the listener of this test is registered in the entity manager of this kernel
        $this->client->disableReboot();
        self::databaseTool()->loadFixtures([LoadScheduledCommandData::class]);
        $this->em = self::entityManager();
        $this->logger = new class extends AbstractLogger {
            /** @var list<array<mixed>> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $this->listen(self::service(TokenStorageInterface::class, 'security.token_storage'));
    }

    private function listen(?TokenStorageInterface $tokenStorage): void
    {
        $this->em->getEventManager()->addEventListener(self::EVENTS, new AuditLogListener(
            $this->logger,
            self::service(ScheduledCommandLocker::class),
            self::service(RequestStack::class, 'request_stack'),
            $tokenStorage,
        ));
    }

    private function post(string $action, int $id): void
    {
        $crawler = $this->client->request('GET', '/command-scheduler/list');
        $this->client->submit($crawler->filter(sprintf('form[action="/command-scheduler/action/%s/%d"]', $action, $id))->form());
        self::assertResponseRedirects();
    }

    /**
     * The bundle registers the listener for every event it needs.
     */
    public function testIsRegistered(): void
    {
        foreach (self::EVENTS as $event) {
            $listeners = array_filter($this->em->getEventManager()->getListeners($event), static fn (object $listener): bool => $listener instanceof AuditLogListener);
            // one of the bundle, one of this test
            $this->assertCount(2, $listeners, $event);
        }
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function actionProvider(): iterable
    {
        yield 'disable' => ['toggle', 1, 'disabled'];
        yield 'enable' => ['toggle', 3, 'enabled'];
        yield 'execute' => ['execute', 1, 'execution requested'];
        yield 'unlock' => ['unlock', 2, 'unlocked'];
        yield 'remove' => ['remove', 1, 'removed'];
    }

    #[DataProvider('actionProvider')]
    public function testActionsOfTheGui(string $action, int $id, string $expected): void
    {
        $command = self::findCommand($id, $this->em);
        $context = ['action' => $expected, 'name' => $command->getName(), 'command' => $command->getCommand(), 'source' => 'web', 'user' => 'admin'];

        $this->client->loginUser(new InMemoryUser('admin', 'admin', ['ROLE_ADMIN']));
        $this->post($action, $id);

        $this->assertSame([['notice', 'Scheduled command '.$expected, $context]], $this->logger->records);
    }

    /**
     * Only the names of the changed fields: the values can contain secrets.
     */
    public function testChangesOfTheConsole(): void
    {
        $command = new ScheduledCommand()->setName('new')->setCommand('about')->setCronExpression('@daily');
        $this->em->persist($command);
        $this->em->flush();

        $command->setArguments('--token=s3cret')->setPingBackUrl('https://hc-ping.com/s3cret');
        $command->setDisabled(true);
        $this->em->flush();

        // nothing changed
        $this->em->flush();

        $actor = ['source' => 'console', 'user' => null];
        $this->assertSame([
            ['notice', 'Scheduled command created', ['action' => 'created', 'name' => 'new', 'command' => 'about', ...$actor]],
            ['notice', 'Scheduled command updated', ['action' => 'updated', 'name' => 'new', 'command' => 'about', 'fields' => ['arguments', 'pingBackUrl'], ...$actor]],
            ['notice', 'Scheduled command disabled', ['action' => 'disabled', 'name' => 'new', 'command' => 'about', ...$actor]],
        ], $this->logger->records);
    }

    /**
     * The scheduler locks and unlocks the command and stores its state with every run: no entries.
     */
    public function testExecutionsAreNotLogged(): void
    {
        $command = self::findCommand(4, $this->em);
        $this->assertTrue($command->isExecuteImmediately());

        self::service(CommandSchedulerExecution::class)->execute($command, 'test');

        $this->em->clear();
        $this->assertFalse(self::findCommand(4, $this->em)->isExecuteImmediately());
        $this->assertSame([], $this->logger->records);
        $this->assertFalse(self::service(ScheduledCommandLocker::class)->isReleasing());
    }

    /**
     * A failed flush changed nothing: its entries must not be logged with the next one.
     */
    public function testFailedFlushIsNotLogged(): void
    {
        $listener = new AuditLogListener($this->logger, self::service(ScheduledCommandLocker::class), new RequestStack());
        $listener->postPersist(new \Doctrine\ORM\Event\PostPersistEventArgs(new ScheduledCommand()->setName('failed'), $this->em));

        $listener->preFlush();
        $listener->postFlush();

        $this->assertSame([], $this->logger->records);
    }

    public function testOtherEntitiesAreIgnored(): void
    {
        $listener = new AuditLogListener($this->logger, self::service(ScheduledCommandLocker::class), new RequestStack());
        $listener->postPersist(new \Doctrine\ORM\Event\PostPersistEventArgs(new \stdClass(), $this->em));
        $listener->postUpdate(new \Doctrine\ORM\Event\PostUpdateEventArgs(new \stdClass(), $this->em));
        $listener->postFlush();

        $this->assertSame([], $this->logger->records);
    }

    /**
     * "Switch user": the real user is logged as well.
     */
    public function testImpersonator(): void
    {
        $admin = new UsernamePasswordToken(new InMemoryUser('admin', null), 'main');
        $storage = new TokenStorage();
        $storage->setToken(new SwitchUserToken(new InMemoryUser('alice', null), 'main', [], $admin));
        $listener = new AuditLogListener($this->logger, self::service(ScheduledCommandLocker::class), new RequestStack(), $storage);

        $listener->postPersist(new \Doctrine\ORM\Event\PostPersistEventArgs(new ScheduledCommand()->setName('new')->setCommand('about'), $this->em));
        $listener->postFlush();

        $this->assertSame(
            ['action' => 'created', 'name' => 'new', 'command' => 'about', 'source' => 'console', 'user' => 'alice', 'impersonator' => 'admin'],
            $this->logger->records[0][2] ?? null,
        );
    }
}
