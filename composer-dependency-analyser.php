<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

/*
 * vendor/bin/composer-dependency-analyser (CI: code_checks): every package the bundle's code uses is required in
 * composer.json, and every required package is used.
 *
 * The bundle lives in the repository root ("" in autoload.psr-4): the production code is listed explicitly, so
 * vendor/, build/ and the tests are not scanned as production code.
 */
$config = new Configuration();

$config
    ->disableComposerAutoloadPathScan()
    ->addPathsToScan([
        'Attribute', 'Command', 'Controller', 'DependencyInjection', 'Entity', 'Event', 'EventSubscriber', 'Exception',
        'Form', 'Migrations', 'Notification', 'PingBack', 'Resources/config', 'Schedule', 'Service', 'SymfonyScheduler',
        'Sync', 'Twig', 'Validator', 'DukecityCommandSchedulerBundle.php',
    ], false)
    // the fixtures are only loaded by the tests (doctrine/data-fixtures is a dev dependency)
    ->addPathsToScan(['Fixtures', 'Tests', 'Resources/doc/integrations', 'bin'], true)
    // the tests may use what the dev tools (security-bundle, easyadmin, ...) bring along
    ->ignoreErrorsOnPaths(['Fixtures', 'Tests', 'Resources/doc/integrations', 'bin'], [ErrorType::SHADOW_DEPENDENCY])

    // used by the templates and the configuration, not by PHP code: asset() in Twig
    ->ignoreErrorsOnPackage('symfony/asset', [ErrorType::UNUSED_DEPENDENCY])
    // used by PHP code only through services (the translator, the CSRF token manager of the forms and the list
    // actions, the Twig integration of the controllers); the tests reference their classes
    ->ignoreErrorsOnPackages(
        ['symfony/security-csrf', 'symfony/translation', 'symfony/twig-bundle'],
        [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV],
    )
    // the functions of the PHP service configurator are defined in a file that is not autoloaded
    ->ignoreUnknownFunctionsRegex('~^Symfony\\\\Component\\\\DependencyInjection\\\\Loader\\\\Configurator\\\\~')

    // optional features: suggested in composer.json, guarded with class_exists() / interface_exists() / a config check
    ->ignoreErrorsOnPackages([
        'doctrine/migrations',    // register_migrations
        'symfony/http-client',    // ping_back
        'symfony/messenger',      // ping_back_async, symfony_scheduler
        'symfony/notifier',       // monitor_mail, failure_notification
        'symfony/process',        // process_isolation
        'symfony/scheduler',      // symfony_scheduler
    ], [ErrorType::DEV_DEPENDENCY_IN_PROD])
    ->ignoreErrorsOnPackages([
        'symfony/http-client-contracts', // ping_back, with symfony/http-client
        'symfony/security-core',         // access_role, with symfony/security-bundle
    ], [ErrorType::SHADOW_DEPENDENCY])
    // scheduler:start / scheduler:stop check for pcntl, the pid file check for posix (suggested in composer.json)
    ->ignoreErrorsOnExtensions(['ext-pcntl', 'ext-posix'], [ErrorType::SHADOW_DEPENDENCY])
    // symfony/string requires symfony/polyfill-ctype and symfony/polyfill-mbstring: no need for the extensions
    ->ignoreErrorsOnExtensions(['ext-ctype', 'ext-mbstring'], [ErrorType::SHADOW_DEPENDENCY]);

// \SortDirection (ExecutionHistory) is built into PHP 8.6: the polyfill is used on PHP 8.5 only
if (\PHP_VERSION_ID >= 80600) {
    $config->ignoreErrorsOnPackage('symfony/polyfill-php86', [ErrorType::UNUSED_DEPENDENCY]);
}

return $config;
