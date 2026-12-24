<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Command\AddCommand;
use Dukecity\CommandSchedulerBundle\Command\DisableCommand;
use Dukecity\CommandSchedulerBundle\Command\EnableCommand;
use Dukecity\CommandSchedulerBundle\Command\ExecuteCommand;
use Dukecity\CommandSchedulerBundle\Command\ExecuteImmediatelyCommand;
use Dukecity\CommandSchedulerBundle\Command\HistoryCommand;
use Dukecity\CommandSchedulerBundle\Command\ListCommand;
use Dukecity\CommandSchedulerBundle\Command\MonitorCommand;
use Dukecity\CommandSchedulerBundle\Command\RemoveCommand;
use Dukecity\CommandSchedulerBundle\Command\StartSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Command\StopSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Command\SyncCommand;
use Dukecity\CommandSchedulerBundle\Command\TestCommand;
use Dukecity\CommandSchedulerBundle\Command\UnlockCommand;
use Dukecity\CommandSchedulerBundle\Controller\ApiV2Controller;
use Dukecity\CommandSchedulerBundle\Controller\DetailController;
use Dukecity\CommandSchedulerBundle\Controller\ListController;
use Dukecity\CommandSchedulerBundle\EventSubscriber\AccessRoleSubscriber;
use Dukecity\CommandSchedulerBundle\EventSubscriber\AuditLogListener;
use Dukecity\CommandSchedulerBundle\EventSubscriber\MonitorNotificationSubscriber;
use Dukecity\CommandSchedulerBundle\EventSubscriber\PingBackSubscriber;
use Dukecity\CommandSchedulerBundle\EventSubscriber\SchedulerCommandSubscriber;
use Dukecity\CommandSchedulerBundle\Form\Type\CommandChoiceType;
use Dukecity\CommandSchedulerBundle\Form\Type\ScheduledCommandType;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackSender;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\DueCommands;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ProcessCommandRunner;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Dukecity\CommandSchedulerBundle\Sync\ScheduledCommandSynchronizer;
use Dukecity\CommandSchedulerBundle\Twig\CronExpressionExtension;
use Dukecity\CommandSchedulerBundle\Twig\PingBackExtension;
use Dukecity\CommandSchedulerBundle\Validator\Constraints\AllowedCommandValidator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ReferenceConfigurator;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Every argument is explicit (no autowiring), every service is private except the controllers. The services are
 * registered under their class name: applications can autowire them by type.
 *
 * Services of optional features (process_isolation, execution_history, symfony_scheduler, failure_notification,
 * ping_back_async) are registered by DukecityCommandSchedulerExtension; references to them are nullOnInvalid().
 */
return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();
    $services->defaults()->private()->autowire(false);

    // a bundle option, e.g. $option('lock_timeout')
    $option = static fn (string $name): string => '%dukecity_command_scheduler.'.$name.'%';
    // a new reference on every call: nullOnInvalid() changes the reference it is called on
    $store = static fn (): ReferenceConfigurator => service(ScheduledCommandStore::class);
    $history = static fn (): ReferenceConfigurator => service(ExecutionHistory::class)->nullOnInvalid();

    // the entity manager configured with "doctrine_manager" (not necessarily the default one)
    $services->set(ScheduledCommandStore::class)->args([
        inline_service(EntityManagerInterface::class)
            ->factory([service('doctrine'), 'getManager'])
            ->args([$option('doctrine_manager')]),
        $option('scheduled_command_class'),
    ]);

    // scheduled commands: create, validate, store, lock, select, synchronize

    $services->set(ScheduledCommandFactory::class)->args([$option('scheduled_command_class')]);
    $services->set(ScheduledCommandManager::class)->args([$store(), service('validator'), service('event_dispatcher')]);
    $services->set(ScheduledCommandLocker::class)->args([$store(), service('logger'), service('clock')]);
    $services->set(DueCommands::class)->args([$store(), service('clock')]);
    $services->set(ScheduledCommandSynchronizer::class)->args([
        $store(),
        service(ScheduledCommandFactory::class),
        service(ScheduledCommandManager::class),
        [], // the definitions, set by ScheduledCommandDefinitionPass
    ]);

    // which console commands can be scheduled

    $services->set(CommandPolicy::class)->args([
        $option('excluded_command_namespaces'),
        $option('included_command_namespaces'),
        $option('excluded_commands'),
        $option('allow_dangerous_commands'),
        $option('included_commands'),
        $option('allowed_dangerous_commands'),
    ]);
    $services->set(CommandParser::class)->args([service('console.command_loader'), service(CommandPolicy::class)]);
    $services->set(AllowedCommandValidator::class)
        ->args([service(CommandPolicy::class), service('console.command_loader')])
        ->tag('validator.constraint_validator');

    // execution and monitoring

    $services->set(CommandSchedulerExecution::class)->args([
        service('kernel'),
        $option('log_path'),
        service('logger'),
        service('event_dispatcher'),
        service('doctrine'),
        $option('doctrine_manager'),
        $store(),
        service(ScheduledCommandLocker::class),
        service(CommandPolicy::class),
        service(ProcessCommandRunner::class)->nullOnInvalid(),
        $history(),
    ]);
    $services->set(SchedulerMonitor::class)
        ->args([$store(), service('event_dispatcher'), $option('lock_timeout'), service('clock')]);

    // GUI and API

    $controller = static fn (string $class, array $arguments) => $services->set($class)
        ->args($arguments)
        ->public()
        // AbstractController receives its service locator through the #[Required] setContainer()
        ->autowire()
        ->tag('container.service_subscriber')
        ->tag('controller.service_arguments');

    $controller(ListController::class, [$store(), service(ScheduledCommandLocker::class), service('translator'), $history()]);
    $controller(DetailController::class, [
        $store(),
        service(ScheduledCommandFactory::class),
        service(ScheduledCommandManager::class),
        service('translator'),
    ]);
    $controller(ApiV2Controller::class, [
        $store(),
        service(CommandParser::class),
        service('logger'),
        service(SchedulerMonitor::class),
        $history(),
        $option('monitor_endpoint_details'),
    ]);

    $services->set(ScheduledCommandType::class)->args([$option('scheduled_command_class')])->tag('form.type');
    $services->set(CommandChoiceType::class)
        ->args([service(CommandParser::class)])
        ->tag('form.type', ['alias' => 'command_choice']);
    $services->set(CronExpressionExtension::class)->tag('twig.extension');
    $services->set(PingBackExtension::class)->tag('twig.extension');

    // console commands

    $command = static fn (string $class, array $arguments = []) => $services->set($class)
        ->args($arguments)
        ->tag('console.command');

    $command(ExecuteCommand::class, [service(CommandSchedulerExecution::class), service(DueCommands::class), '%kernel.environment%', '%kernel.cache_dir%']);
    $command(StartSchedulerCommand::class, [
        $store(),
        $option('pid_file'),
        service('clock'),
        service('logger'),
        service('doctrine'),
        $option('doctrine_manager'),
    ]);
    $command(StopSchedulerCommand::class, [$option('pid_file')]);
    $command(MonitorCommand::class, [
        service(SchedulerMonitor::class),
        service('time.datetime_formatter'),
        $option('monitor_mail'),
        $option('monitor_mail_subject'),
        $option('send_ok'),
    ]);
    $command(ListCommand::class, [$store(), service('time.datetime_formatter')]);
    $command(HistoryCommand::class, [$store(), $history()]);
    $command(AddCommand::class, [service(ScheduledCommandManager::class), service(ScheduledCommandFactory::class)]);
    $command(SyncCommand::class, [service(ScheduledCommandSynchronizer::class)]);
    $command(UnlockCommand::class, [$store(), service(ScheduledCommandLocker::class), $option('lock_timeout')]);
    $command(RemoveCommand::class, [$store()]);
    $command(DisableCommand::class, [$store()]);
    $command(EnableCommand::class, [$store()]);
    $command(ExecuteImmediatelyCommand::class, [$store()]);
    $command(TestCommand::class);

    // event subscribers; symfony/notifier and symfony/http-client are optional

    $services->set(AccessRoleSubscriber::class)
        ->args([$option('access_role'), service('security.authorization_checker')->nullOnInvalid()])
        ->tag('kernel.event_subscriber');
    $auditLog = $services->set(AuditLogListener::class)
        ->args([
            service('logger'),
            service(ScheduledCommandLocker::class),
            service('request_stack'),
            service('security.token_storage')->nullOnInvalid(),
        ])
        // its own channel with symfony/monolog-bundle, ignored without it
        ->tag('monolog.logger', ['channel' => 'command_scheduler_audit']);
    foreach (['preFlush', 'postPersist', 'postUpdate', 'postRemove', 'postFlush'] as $event) {
        $auditLog->tag('doctrine.event_listener', ['event' => $event]);
    }
    $services->set(SchedulerCommandSubscriber::class)->args([service('logger')])->tag('kernel.event_subscriber');

    $services->set(PingBackSender::class)->args([
        service('logger'),
        interface_exists(HttpClientInterface::class) ? service('http_client')->nullOnInvalid() : null,
        $option('ping_back_allow_private_network'),
    ]);
    $services->set(PingBackSubscriber::class)
        ->args([
            service(PingBackSender::class),
            $option('ping_back'),
            $option('ping_back_failed'),
            null, // the message bus, set by the extension with "ping_back_async"
            service('logger'),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(MonitorNotificationSubscriber::class)
        ->args([
            service('logger'),
            interface_exists(NotifierInterface::class) ? service('notifier')->nullOnInvalid() : null,
            $option('monitor_mail'),
            $option('monitor_mail_subject'),
        ])
        ->tag('kernel.event_subscriber');
};
