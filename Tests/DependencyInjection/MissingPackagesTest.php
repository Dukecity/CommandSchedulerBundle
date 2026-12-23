<?php

namespace Dukecity\CommandSchedulerBundle\Tests\DependencyInjection;

use Dukecity\CommandSchedulerBundle\DependencyInjection\DukecityCommandSchedulerExtension;
use Dukecity\CommandSchedulerBundle\EventSubscriber\MonitorNotificationSubscriber;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackSender;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The optional packages ("suggest" in composer.json) are not installed. In separate processes: a class that is already
 * loaded can't be hidden.
 */
#[RunTestsInSeparateProcesses]
class MissingPackagesTest extends TestCase
{
    /**
     * Classes and interfaces whose name starts with one of the prefixes are not found by the autoloaders.
     */
    private static function hide(string ...$prefixes): void
    {
        foreach (spl_autoload_functions() as $autoloader) {
            spl_autoload_unregister($autoloader);
            spl_autoload_register(static function (string $class) use ($autoloader, $prefixes): void {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($class, $prefix)) {
                        return;
                    }
                }

                $autoloader($class);
            });
        }
    }

    public function testNotifierAndHttpClientAreOptional(): void
    {
        self::hide('Symfony\\Component\\Notifier\\', 'Symfony\\Contracts\\HttpClient\\', 'Symfony\\Component\\HttpClient\\');

        $builder = new ContainerBuilder();
        new DukecityCommandSchedulerExtension()->load([], $builder);

        $this->assertNull($builder->getDefinition(MonitorNotificationSubscriber::class)->getArgument(1));
        $this->assertNull($builder->getDefinition(PingBackSender::class)->getArgument(1));

        // without symfony/http-client no ping back is sent
        $this->assertFalse(new PingBackSender(new NullLogger())->send('ping', 'https://example.com/ping'));
    }

    public function testAsyncPingBackRequiresSymfonyMessenger(): void
    {
        self::hide('Symfony\\Component\\Messenger\\');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('composer require symfony/messenger');

        new DukecityCommandSchedulerExtension()->load([['ping_back_async' => true]], new ContainerBuilder());
    }

    public function testFailureNotificationRequiresSymfonyNotifier(): void
    {
        self::hide('Symfony\\Component\\Notifier\\');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('composer require symfony/notifier');

        new DukecityCommandSchedulerExtension()->load([['failure_notification' => true]], new ContainerBuilder());
    }

    public function testProcessIsolationRequiresSymfonyProcess(): void
    {
        self::hide('Symfony\\Component\\Process\\');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('composer require symfony/process');

        new DukecityCommandSchedulerExtension()->load([['process_isolation' => true]], new ContainerBuilder());
    }

    public function testSymfonySchedulerRequiresItsPackages(): void
    {
        self::hide('Symfony\\Component\\Scheduler\\');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('composer require symfony/scheduler symfony/messenger');

        new DukecityCommandSchedulerExtension()->load([['symfony_scheduler' => true]], new ContainerBuilder());
    }
}
