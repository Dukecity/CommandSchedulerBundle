<?php

/** @noinspection PhpFullyQualifiedNameUsageInspection */

namespace App\Tests\App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Class AppKernel.
 */
class AppKernel extends Kernel
{
    // use MicroKernelTrait;

    public function __construct()
    {
        parent::__construct('test', true);
    }

    /**
     * Register Bundles for test-configuration.
     *
     * @return list<\Symfony\Component\HttpKernel\Bundle\BundleInterface>
     */
    public function registerBundles(): array
    {
        return [
            new \Symfony\Bundle\FrameworkBundle\FrameworkBundle(),
            new \Symfony\Bundle\TwigBundle\TwigBundle(),
            new \Doctrine\Bundle\DoctrineBundle\DoctrineBundle(),
            new \Doctrine\Bundle\FixturesBundle\DoctrineFixturesBundle(),
            new \Dukecity\CommandSchedulerBundle\DukecityCommandSchedulerBundle(),
            new \Liip\TestFixturesBundle\LiipTestFixturesBundle(),
            // \Symfony\Bundle\DebugBundle\DebugBundle::class => ['dev' => true, 'test' => true],
            new \Symfony\Bundle\DebugBundle\DebugBundle(),
            // new \Symfony\Bundle\WebProfilerBundle\WebProfilerBundle(),
            // new \DAMA\DoctrineTestBundle\DAMADoctrineTestBundle::class => ['test' => true],
            new \Knp\Bundle\TimeBundle\KnpTimeBundle(),
        ];
    }

    /**
     * @throws \Exception
     */
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(__DIR__.'/config/config_'.$this->getEnvironment().'.yml');
    }

    public function getCacheDir(): string
    {
        return TestPaths::buildDir().'/cache/'.$this->getEnvironment();
    }

    public function getLogDir(): string
    {
        return TestPaths::buildDir().'/kernel_logs/'.$this->getEnvironment();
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
