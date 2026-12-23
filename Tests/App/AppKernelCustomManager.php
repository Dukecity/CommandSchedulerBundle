<?php

namespace App\Tests\App;

use Dukecity\CommandSchedulerBundle\DukecityCommandSchedulerBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Kernel for integration tests with two entity managers:
 * "default" (no scheduler entity) and "scheduler" (configured via doctrine_manager).
 */
class AppKernelCustomManager extends Kernel
{
    public function __construct()
    {
        parent::__construct('test_custom_manager', true);
    }

    /**
     * @return list<\Symfony\Component\HttpKernel\Bundle\BundleInterface>
     */
    public function registerBundles(): array
    {
        return [
            new \Symfony\Bundle\FrameworkBundle\FrameworkBundle(),
            new \Symfony\Bundle\TwigBundle\TwigBundle(),
            new \Doctrine\Bundle\DoctrineBundle\DoctrineBundle(),
            new \Doctrine\Bundle\FixturesBundle\DoctrineFixturesBundle(),
            new DukecityCommandSchedulerBundle(),
            new \Liip\TestFixturesBundle\LiipTestFixturesBundle(),
            new \Knp\Bundle\TimeBundle\KnpTimeBundle(),
        ];
    }

    /**
     * @throws \Exception
     */
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(__DIR__.'/config/config_custom_manager.yml');
    }

    public function getCacheDir(): string
    {
        return TestPaths::buildDir().'/cache/test_custom_manager';
    }

    public function getLogDir(): string
    {
        return TestPaths::buildDir().'/kernel_logs/test_custom_manager';
    }

    /**
     * %test.build_dir%: the databases and the pid file of the test configurations.
     *
     * @return array<mixed>
     */
    protected function getKernelParameters(): array
    {
        return ['test.build_dir' => TestPaths::buildDir()] + parent::getKernelParameters();
    }
}
