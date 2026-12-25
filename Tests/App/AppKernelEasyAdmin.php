<?php

namespace App\Tests\App;

/**
 * Test kernel with EasyAdmin and the CRUD controller template from Resources/doc/integrations/easyadmin/.
 */
class AppKernelEasyAdmin extends AppKernel
{
    /**
     * @return list<\Symfony\Component\HttpKernel\Bundle\BundleInterface>
     */
    public function registerBundles(): array
    {
        return [
            ...parent::registerBundles(),
            new \Symfony\Bundle\SecurityBundle\SecurityBundle(),
            // registered by Symfony Flex in real apps, required by EasyAdmin's templates
            new \Symfony\UX\TwigComponent\TwigComponentBundle(),
            new \Twig\Extra\TwigExtraBundle\TwigExtraBundle(),
            new \EasyCorp\Bundle\EasyAdminBundle\EasyAdminBundle(),
        ];
    }

    public function registerContainerConfiguration(\Symfony\Component\Config\Loader\LoaderInterface $loader): void
    {
        $loader->load(__DIR__.'/config/config_easyadmin.yml');
    }

    public function getCacheDir(): string
    {
        return TestPaths::buildDir().'/cache/test_easyadmin';
    }

    public function getLogDir(): string
    {
        return TestPaths::buildDir().'/kernel_logs/test_easyadmin';
    }
}
