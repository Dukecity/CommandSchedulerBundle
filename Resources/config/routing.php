<?php

declare(strict_types=1);

use Dukecity\CommandSchedulerBundle\Controller\ApiController;
use Dukecity\CommandSchedulerBundle\Controller\ApiV2Controller;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routingConfigurator): void {
    $routingConfigurator->add('dukecity_command_scheduler_list', '/command-scheduler/list')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ListController::indexAction'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_history', '/command-scheduler/history/{id}')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ListController::historyAction'])
        ->requirements(['id' => '\d+'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_monitor', '/command-scheduler/monitor')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ApiController::monitorAction'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_list', '/command-scheduler/api/list')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ApiController::listAction'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_console_commands', '/command-scheduler/api/console_commands')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ApiController::getConsoleCommands'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_console_commands_details', '/command-scheduler/api/console_commands_details/{commands}')
        ->defaults(
            ['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ApiController::getConsoleCommandsDetails',
             'commands' => 'all'
            ])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_translate_cron_expression',
            '/command-scheduler/api/trans_cron_expression/{cronExpression}/{lang}')
        ->defaults(
            ['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ApiController::translateCronExpression',
                'lang' => 'en'
            ])
        ->requirements(['lang' => ApiController::CRON_LANG_REQUIREMENT])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_action_toggle', '/command-scheduler/action/toggle/{id}')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ListController::toggleAction'])
        ->requirements(['id' => '\d+'])
        ->methods(['POST']);

    $routingConfigurator->add('dukecity_command_scheduler_action_remove', '/command-scheduler/action/remove/{id}')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ListController::removeAction'])
        ->requirements(['id' => '\d+'])
        ->methods(['POST']);

    $routingConfigurator->add('dukecity_command_scheduler_action_execute', '/command-scheduler/action/execute/{id}')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ListController::executeAction'])
        ->requirements(['id' => '\d+'])
        ->methods(['POST']);

    $routingConfigurator->add('dukecity_command_scheduler_action_unlock', '/command-scheduler/action/unlock/{id}')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\ListController::unlockAction'])
        ->requirements(['id' => '\d+'])
        ->methods(['POST']);

    $routingConfigurator->add('dukecity_command_scheduler_detail_edit', '/command-scheduler/detail/edit/{id}')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\DetailController::edit'])
        ->requirements(['id' => '\d+'])
        ->methods(['GET', 'HEAD', 'POST']);

    $routingConfigurator->add('dukecity_command_scheduler_detail_new', '/command-scheduler/detail/edit')
        ->defaults(['_controller' => 'Dukecity\CommandSchedulerBundle\Controller\DetailController::edit'])
        ->methods(['GET', 'HEAD', 'POST']);

    // API v2, read only (see ApiV2Controller)
    $routingConfigurator->add('dukecity_command_scheduler_api_v2_commands', '/command-scheduler/api/v2/commands')
        ->defaults(['_controller' => ApiV2Controller::class.'::listCommands'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_v2_command', '/command-scheduler/api/v2/commands/{id}')
        ->defaults(['_controller' => ApiV2Controller::class.'::getCommand'])
        ->requirements(['id' => '\\d+'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_v2_command_executions', '/command-scheduler/api/v2/commands/{id}/executions')
        ->defaults(['_controller' => ApiV2Controller::class.'::listExecutions'])
        ->requirements(['id' => '\\d+'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_v2_monitor', '/command-scheduler/api/v2/monitor')
        ->defaults(['_controller' => ApiV2Controller::class.'::monitor'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_v2_console_commands', '/command-scheduler/api/v2/console-commands')
        ->defaults(['_controller' => ApiV2Controller::class.'::listConsoleCommands'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_v2_console_command_details', '/command-scheduler/api/v2/console-commands/details')
        ->defaults(['_controller' => ApiV2Controller::class.'::consoleCommandDetails'])
        ->methods(['GET', 'HEAD']);

    $routingConfigurator->add('dukecity_command_scheduler_api_v2_cron_translate', '/command-scheduler/api/v2/cron-expressions/translate')
        ->defaults(['_controller' => ApiV2Controller::class.'::translateCronExpression'])
        ->methods(['GET', 'HEAD']);
};
