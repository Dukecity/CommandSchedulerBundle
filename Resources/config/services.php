<?php

declare(strict_types=1);

use Dukecity\CommandSchedulerBundle\Command\AddCommand;
use Dukecity\CommandSchedulerBundle\Command\DisableCommand;
use Dukecity\CommandSchedulerBundle\Command\ExecuteImmediatelyCommand;
use Dukecity\CommandSchedulerBundle\Command\ExecuteCommand;
use Dukecity\CommandSchedulerBundle\Command\MonitorCommand;
use Dukecity\CommandSchedulerBundle\Command\RemoveCommand;
use Dukecity\CommandSchedulerBundle\Command\StartSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Command\StopSchedulerCommand;
use Dukecity\CommandSchedulerBundle\Command\TestCommand;
use Dukecity\CommandSchedulerBundle\Command\UnlockCommand;
use Dukecity\CommandSchedulerBundle\Controller\DetailController;
use Dukecity\CommandSchedulerBundle\Controller\ApiController;
use Dukecity\CommandSchedulerBundle\Controller\ListController;
use Dukecity\CommandSchedulerBundle\EventSubscriber\SchedulerCommandSubscriber;
use Dukecity\CommandSchedulerBundle\Form\Type\CommandChoiceType;
use Dukecity\CommandSchedulerBundle\Form\Type\ScheduledCommandType;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Command\ListCommand;
use Dukecity\CommandSchedulerBundle\Service\CommandSchedulerExecution;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandQueryService;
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

    $services->defaults()
        ->public()
        ->autowire(true);

    $services->set(ScheduledCommandFactory::class)
        ->args(
            [
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        );

    $services->set(ScheduledCommandQueryService::class)
        ->args(
            [
                $entityManager(),
                '%dukecity_command_scheduler.scheduled_command_class%',
                service('clock')->nullOnInvalid(),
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
        ->call('setManagerRegistry', [service('doctrine')])
        ->call('setManagerName', ['%dukecity_command_scheduler.doctrine_manager%'])
        ->call('setTranslator', [service('translator')])
        ->call('setScheduledCommandClass', ['%dukecity_command_scheduler.scheduled_command_class%'])
        ->call('setScheduledCommandFactory', [service(ScheduledCommandFactory::class)])
        ->tag('container.service_subscriber')
        ->tag('controller.service_arguments');

    $services->set(ListController::class)
        ->call('setManagerRegistry', [service('doctrine')])
        ->call('setManagerName', ['%dukecity_command_scheduler.doctrine_manager%'])
        ->call('setTranslator', [service('translator')])
        ->call('setScheduledCommandClass', ['%dukecity_command_scheduler.scheduled_command_class%'])
        ->tag('container.service_subscriber')
        ->tag('controller.service_arguments');

    $services->set(CommandParser::class)
        ->args(
            [
                service('kernel'),
                '%dukecity_command_scheduler.excluded_command_namespaces%',
                '%dukecity_command_scheduler.included_command_namespaces%',
                '%dukecity_command_scheduler.excluded_commands%',
                '%dukecity_command_scheduler.allow_dangerous_commands%',
                '%dukecity_command_scheduler.included_commands%',
            ]
        );

    $services->set(ApiController::class)
        ->call('setManagerRegistry', [service('doctrine')])
        ->call('setManagerName', ['%dukecity_command_scheduler.doctrine_manager%'])
        ->call('setTranslator', [service('translator')])
        ->call('setLockTimeout', ['%dukecity_command_scheduler.lock_timeout%'])
        ->call('setLogger', [service('logger')])
        ->call('setCommandParser', [service(CommandParser::class)])
        ->call('setScheduledCommandClass', ['%dukecity_command_scheduler.scheduled_command_class%'])
        ->call('setQueryService', [service(ScheduledCommandQueryService::class)])
        ->call('setMonitorDetails', ['%dukecity_command_scheduler.monitor_endpoint_details%'])
        ->tag('container.service_subscriber')
        ->tag('controller.service_arguments')
    ;

    $services->set(CommandSchedulerExecution::class)
        ->args(
            [
                service('kernel'),
                service('parameter_bag'),
                service('logger'),
                service('event_dispatcher'),
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
                '%dukecity_command_scheduler.scheduled_command_class%',
                service(CommandParser::class),
            ]
        )
    ;

    $services->set(CommandChoiceType::class)
        ->tag('form.type', ['alias' => 'command_choice']);

    $services->set(ExecuteCommand::class)
        ->args(
            [
                service(CommandSchedulerExecution::class),
                service(ScheduledCommandQueryService::class),
            ]
        )
        ->tag('console.command');

    $services->set(MonitorCommand::class)
        ->args(
            [
                service('event_dispatcher'),
                service('time.datetime_formatter'),
                '%dukecity_command_scheduler.lock_timeout%',
                '%dukecity_command_scheduler.monitor_mail%',
                '%dukecity_command_scheduler.monitor_mail_subject%',
                '%dukecity_command_scheduler.send_ok%',
                service(ScheduledCommandQueryService::class),
            ]
        )
        ->tag('console.command');

    $services->set(ListCommand::class)
        ->args(
            [
                service('doctrine'),
                service('time.datetime_formatter'),
                '%dukecity_command_scheduler.doctrine_manager%',
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        )
        ->tag('console.command');

    $services->set(UnlockCommand::class)
        ->args(
            [
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
                '%dukecity_command_scheduler.lock_timeout%',
                '%dukecity_command_scheduler.scheduled_command_class%',
                service(ScheduledCommandQueryService::class),
            ]
        )
        ->tag('console.command');

    $services->set(AddCommand::class)
        ->args(
            [
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
                service(ScheduledCommandFactory::class),
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        )
        ->tag('console.command');

    $services->set(RemoveCommand::class)
        ->args(
            [
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        )
        ->tag('console.command');

    $services->set(StartSchedulerCommand::class)
        ->args(
            [
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
                '%dukecity_command_scheduler.pid_file%',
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
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        )
        ->tag('console.command');

    $services->set(ExecuteImmediatelyCommand::class)
        ->args(
            [
                service('doctrine'),
                '%dukecity_command_scheduler.doctrine_manager%',
                '%dukecity_command_scheduler.scheduled_command_class%',
            ]
        )
        ->tag('console.command');


    if(class_exists(\Symfony\Component\Notifier\NotifierInterface::class))
    {$notifier = service('notifier')->nullOnInvalid();}
    else { $notifier = null; }

    if(class_exists(\Symfony\Contracts\HttpClient\HttpClientInterface::class))
    {$httpClient = service('http_client')->nullOnInvalid();}
    else { $httpClient = null; }

    $services->set(SchedulerCommandSubscriber::class)
        ->args(
            [
                service('logger'),
                $entityManager(),
                $httpClient,
                $notifier,
                '%dukecity_command_scheduler.monitor_mail%',
                '%dukecity_command_scheduler.monitor_mail_subject%',
                '%dukecity_command_scheduler.ping_back_provider%',
                '%dukecity_command_scheduler.ping_back%',
                '%dukecity_command_scheduler.ping_back_failed%',
                '%dukecity_command_scheduler.ping_back_allow_private_network%',
            ]
        )
        ->tag('kernel.event_subscriber');
};
