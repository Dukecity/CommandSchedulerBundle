<?php

declare(strict_types=1);

use Dukecity\CommandSchedulerBundle\Command\AddCommand;
use Dukecity\CommandSchedulerBundle\Command\DisableCommand;
use Dukecity\CommandSchedulerBundle\Command\EnableCommand;
use Dukecity\CommandSchedulerBundle\Command\ExecuteImmediatelyCommand;
use Dukecity\CommandSchedulerBundle\Command\ExecuteCommand;
use Dukecity\CommandSchedulerBundle\Command\MonitorCommand;
use Dukecity\CommandSchedulerBundle\Command\RemoveCommand;
use Dukecity\CommandSchedulerBundle\Command\StartSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Command\StopSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Command\TestCommand;
use Dukecity\CommandSchedulerBundle\Command\UnlockCommand;
use Dukecity\CommandSchedulerBundle\Controller\DetailController;
use Dukecity\CommandSchedulerBundle\Controller\ApiV2Controller;
use Dukecity\CommandSchedulerBundle\Controller\ListController;
use Dukecity\CommandSchedulerBundle\EventSubscriber\AccessRoleSubscriber;
use Dukecity\CommandSchedulerBundle\EventSubscriber\MonitorNotificationSubscriber;
use Dukecity\CommandSchedulerBundle\EventSubscriber\PingBackSubscriber;
use Dukecity\CommandSchedulerBundle\PingBack\PingBackSender;
use Dukecity\CommandSchedulerBundle\EventSubscriber\SchedulerCommandSubscriber;
use Dukecity\CommandSchedulerBundle\Form\Type\CommandChoiceType;
use Dukecity\CommandSchedulerBundle\Twig\CronExpressionExtension;
use Dukecity\CommandSchedulerBundle\Form\Type\ScheduledCommandType;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Validator\Constraints\AllowedCommandValidator;
use Dukecity\CommandSchedulerBundle\Command\ListCommand;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\DueCommands;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ProcessCommandRunner;
use Dukecity\CommandSchedulerBundle\Command\HistoryCommand;
use Dukecity\CommandSchedulerBundle\Command\SyncCommand;
use Dukecity\CommandSchedulerBundle\Sync\ScheduledCommandSynchronizer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Doctrine\ORM\EntityManagerInterface;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    // the entity manager configured with "doctrine_manager" (not necessarily the default one);
    // an inline definition can only be used once, so create one per usage
    $entityManager = static fn () => inline_service(EntityManagerInterface::class)
        ->factory([service('doctrine'), 'getManager'])
        ->args(['%dukecity_command_scheduler.doctrine_manager%']);

    $services = $containerConfigurator->services();

    // every argument is explicit; only the controllers are public.
    // Services are registered under their class name: they can be autowired by type.
    $services->defaults()
        ->private()
        ->autowire(false);

    $services->set(ScheduledCommandFactory::class)
        ->args(
            [
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        );

    $services->set(ScheduledCommandStore::class)
        ->args(
            [
                $entityManager(),
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        );

    $services->set(DueCommands::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service('clock'),
            ]
        );

    $services->set(ScheduledCommandLocker::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service('logger'),
                service('clock'),
            ]
        );


    $services->set(ScheduledCommandType::class)
        ->args(
            [
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        )
        ->tag('form.type');

    $services->set(DetailController::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service(ScheduledCommandFactory::class),
                service(ScheduledCommandManager::class),
                service('translator'),
            ]
        )
        ->public()
        // AbstractController receives its service locator through the #[Required] setContainer()
        ->autowire()
        ->tag('container.service_subscriber')
        ->tag('controller.service_arguments');

    $services->set(ListController::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service(ScheduledCommandLocker::class),
                service('translator'),
                service(ExecutionHistory::class)->nullOnInvalid(),
            ]
        )
        ->public()
        // AbstractController receives its service locator through the #[Required] setContainer()
        ->autowire()
        ->tag('container.service_subscriber')
        ->tag('controller.service_arguments');

    $services->set(CommandPolicy::class)
        ->args(
            [
                '%dukecity_command_scheduler.excluded_command_namespaces%',
                '%dukecity_command_scheduler.included_command_namespaces%',
                '%dukecity_command_scheduler.excluded_commands%',
                '%dukecity_command_scheduler.allow_dangerous_commands%',
                '%dukecity_command_scheduler.included_commands%',
            ]
        );

    $services->set(CommandParser::class)
        ->args(
            [
                service('console.command_loader'),
                service(CommandPolicy::class),
            ]
        );

    $services->set(AllowedCommandValidator::class)
        ->args([service(CommandPolicy::class), service('console.command_loader')])
        ->tag('validator.constraint_validator');

    $services->set(ScheduledCommandManager::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service('validator'),
                service('event_dispatcher'),
            ]
        );

    $services->set(ApiV2Controller::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service(CommandParser::class),
                service('logger'),
                service(SchedulerMonitor::class),
                service(ExecutionHistory::class)->nullOnInvalid(),
                '%dukecity_command_scheduler.monitor_endpoint_details%',
            ]
        )
        ->public()
        // AbstractController receives its service locator through the #[Required] setContainer()
        ->autowire()
        ->tag('container.service_subscriber')
        ->tag('controller.service_arguments');

    $services->set(CommandSchedulerExecution::class)
        ->args(
            [
                service('kernel'),
                '%dukecity_command_scheduler.log_path%',
                service('logger'),
                service('event_dispatcher'),
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
                service(ScheduledCommandStore::class),
                service(ScheduledCommandLocker::class),
                service(CommandPolicy::class),
                // registered by the extension with "process_isolation" / "execution_history"
                service(ProcessCommandRunner::class)->nullOnInvalid(),
                service(ExecutionHistory::class)->nullOnInvalid(),
            ]
        )
    ;

    $services->set(CronExpressionExtension::class)
        ->tag('twig.extension');

    $services->set(CommandChoiceType::class)
        ->args([service(CommandParser::class)])
        ->tag('form.type', ['alias' => 'command_choice']);

    $services->set(ExecuteCommand::class)
        ->args(
            [
                service(CommandSchedulerExecution::class),
                service(DueCommands::class),
                '%kernel.environment%',
            ]
        )
        ->tag('console.command');

    $services->set(SchedulerMonitor::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service('event_dispatcher'),
                '%dukecity_command_scheduler.lock_timeout%',
                service('clock'),
            ]
        );

    $services->set(MonitorCommand::class)
        ->args(
            [
                service(SchedulerMonitor::class),
                service('time.datetime_formatter'),
                '%dukecity_command_scheduler.monitor_mail%',
                '%dukecity_command_scheduler.monitor_mail_subject%',
                '%dukecity_command_scheduler.send_ok%',
            ]
        )
        ->tag('console.command');

    $services->set(ListCommand::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service('time.datetime_formatter'),
            ]
        )
        ->tag('console.command');

    $services->set(HistoryCommand::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service(ExecutionHistory::class)->nullOnInvalid(),
            ]
        )
        ->tag('console.command');

    $services->set(UnlockCommand::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service(ScheduledCommandLocker::class),
                '%dukecity_command_scheduler.lock_timeout%',
            ]
        )
        ->tag('console.command');

    $services->set(AddCommand::class)
        ->args(
            [
                service(ScheduledCommandManager::class),
                service(ScheduledCommandFactory::class),
            ]
        )
        ->tag('console.command');

    $services->set(ScheduledCommandSynchronizer::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                service(ScheduledCommandFactory::class),
                service(ScheduledCommandManager::class),
                // the definitions, set by ScheduledCommandDefinitionPass
                [],
            ]
        );

    $services->set(SyncCommand::class)
        ->args(
            [
                service(ScheduledCommandSynchronizer::class),
            ]
        )
        ->tag('console.command');

    $services->set(RemoveCommand::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
            ]
        )
        ->tag('console.command');

    $services->set(StartSchedulerCommand::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
                '%dukecity_command_scheduler.pid_file%',
                service('clock'),
                service('logger'),
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
            ]
        )
        ->tag('console.command');

    $services->set(StopSchedulerCommand::class)
        ->args(
            [
                '%dukecity_command_scheduler.pid_file%',
            ]
        )
        ->tag('console.command');

    $services->set(TestCommand::class)
        ->tag('console.command');

    $services->set(DisableCommand::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
            ]
        )
        ->tag('console.command');

    $services->set(EnableCommand::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
            ]
        )
        ->tag('console.command');

    $services->set(ExecuteImmediatelyCommand::class)
        ->args(
            [
                service(ScheduledCommandStore::class),
            ]
        )
        ->tag('console.command');


    $notifier = interface_exists(\Symfony\Component\Notifier\NotifierInterface::class)
        ? service('notifier')->nullOnInvalid()
        : null;

    $httpClient = interface_exists(\Symfony\Contracts\HttpClient\HttpClientInterface::class)
        ? service('http_client')->nullOnInvalid()
        : null;

    // option "access_role" (no check if null)
    $services->set(AccessRoleSubscriber::class)
        ->args(
            [
                '%dukecity_command_scheduler.access_role%',
                service('security.authorization_checker')->nullOnInvalid(),
            ]
        )
        ->tag('kernel.event_subscriber');

    $services->set(SchedulerCommandSubscriber::class)
        ->args([service('logger')])
        ->tag('kernel.event_subscriber');

    $services->set(PingBackSender::class)
        ->args(
            [
                service('logger'),
                $httpClient,
                '%dukecity_command_scheduler.ping_back_allow_private_network%',
            ]
        );

    $services->set(PingBackSubscriber::class)
        ->args(
            [
                service(PingBackSender::class),
                '%dukecity_command_scheduler.ping_back%',
                '%dukecity_command_scheduler.ping_back_failed%',
                // the message bus, set by the extension with "ping_back_async"
                null,
                service('logger'),
            ]
        )
        ->tag('kernel.event_subscriber');

    $services->set(MonitorNotificationSubscriber::class)
        ->args(
            [
                service('logger'),
                $notifier,
                '%dukecity_command_scheduler.monitor_mail%',
                '%dukecity_command_scheduler.monitor_mail_subject%',
            ]
        )
        ->tag('kernel.event_subscriber');
};
