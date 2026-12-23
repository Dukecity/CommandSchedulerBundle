<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Cron\CronExpression as CronExpressionLib;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Lorisleiva\CronTranslator\CronTranslator;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * JSON API v1.
 *
 * @deprecated since 7.0, use the API v2 (ApiV2Controller, /command-scheduler/api/v2/...). The responses carry a
 *             "Deprecation" header and a "Link" to their successor.
 *
 * @author Julien Guyon <julienguyon@hotmail.com>
 */
class ApiController extends AbstractBaseController
{
    /**
     * Allowed "lang" values of the cron translation: a language code with an optional region ("en", "zh-TW", "pt_BR").
     * The value becomes part of an include path in lorisleiva/cron-translator, so it must never contain path characters.
     */
    public const string CRON_LANG_REQUIREMENT = '[a-zA-Z]{2,3}(?:[-_][a-zA-Z]{2,4})?';

    /** RFC 9745 "Deprecation" header: deprecated since 2026-12-22. */
    public const string DEPRECATION = '@1797897600';

    /**
     * @param bool $monitorDetails option "monitor_endpoint_details": the monitor endpoint lists the failed commands instead of only counting them
     */
    public function __construct(
        ScheduledCommandStore $store,
        private readonly CommandParser $commandParser,
        private readonly LoggerInterface $logger,
        private readonly SchedulerMonitor $monitor,
        private readonly bool $monitorDetails = false,
    ) {
        parent::__construct($store);
    }

    /**
     * @param ScheduledCommandInterface[] $commands
     * @param bool                        $withDetails include ARGUMENTS and LOGFILE (may contain secrets / internal paths)
     *
     * @return array<string, mixed>
     *
     * @throws \Exception
     */
    private function getCommandsAsArray(array $commands, bool $withDetails = true): array
    {
        $jsonArray = [];

        foreach ($commands as $command) {
            $data = [
                'NAME' => $command->getName(),
                'COMMAND' => $command->getCommand(),
                'LAST_RETURN_CODE' => $command->getLastReturnCode(),
                'B_LOCKED' => $command->isLocked(),
                'DH_LAST_EXECUTION' => $command->getLastExecution(),
                'DH_NEXT_EXECUTION' => $command->getNextRunDate(),
                // the command can never run (see CronSchedule::isValid()), DH_NEXT_EXECUTION is null
                'B_INVALID_SCHEDULE' => !CronSchedule::isValid($command->getCronExpression()),
                'TAGS' => $command->getTags(),
            ];

            if ($withDetails) {
                $data['ARGUMENTS'] = $command->getArguments();
                $data['LOGFILE'] = $command->getLogFile();
            }

            $jsonArray[(string) $command->getName()] = $data;
        }

        return $jsonArray;
    }

    /**
     * List all available (with the allowed namespaces) symfony console commands.
     * The commands are grouped by namespaces (like the regular "list" command from symfony.
     */
    public function getConsoleCommands(): JsonResponse
    {
        try {
            return $this->deprecated($this->json($this->commandParser->getCommands()), 'dukecity_command_scheduler_api_v2_console_commands');
        } catch (\Exception $e) {
            $this->logger->error('Get Console Commands by API failed', ['message' => $e->getMessage()]);
        }

        // StatusCode 417 (error)
        return $this->deprecated($this->json([], Response::HTTP_EXPECTATION_FAILED), 'dukecity_command_scheduler_api_v2_console_commands');
    }

    /**
     * Get Details for symfony console commands (if in allowed namespaces).
     *
     * @param string $commands all | list of commands , separated
     *
     * @example cache:clear,assets:install
     */
    public function getConsoleCommandsDetails(string $commands = 'all'): JsonResponse
    {
        return $this->deprecated($this->consoleCommandsDetails($commands), 'dukecity_command_scheduler_api_v2_console_command_details');
    }

    private function consoleCommandsDetails(string $commands): JsonResponse
    {
        try {
            if ('all' !== $commands) {
                return $this->json($this->commandParser->getCommandDetails(explode(',', $commands)));
            }

            // all commands
            return $this->json($this->commandParser->getAllowedCommandDetails());
        } catch (\Exception $e) {
            $this->logger->error('Get Console Commands details by API failed', ['message' => $e->getMessage()]);
        }

        // StatusCode 417 (error)
        return $this->json([], Response::HTTP_EXPECTATION_FAILED);
    }

    /**
     * List all commands.
     */
    public function listAction(): JsonResponse
    {
        return $this->deprecated($this->json($this->getCommandsAsArray($this->getStore()->findAll())), 'dukecity_command_scheduler_api_v2_commands');
    }

    /**
     * External check to monitor the health of the scheduled commands.
     *
     * method checks if there are jobs which are enabled but did not return 0 on last execution or are locked.
     * if a match is found, HTTP status 417 is sent along with {"FAILED": <count>}
     * (or the failed commands without arguments / log files, if "monitor_endpoint_details" is enabled)
     * if no matches found, HTTP status 200 is sent with an empty object.
     */
    public function monitorAction(): JsonResponse
    {
        return $this->deprecated($this->monitorResponse(), 'dukecity_command_scheduler_api_v2_monitor');
    }

    private function monitorResponse(): JsonResponse
    {
        $report = $this->monitor->check();

        if ($report->isHealthy()) {
            // HTTP_OK: no failed or timeout commands
            return new JsonResponse();
        }

        $this->logger->debug('MonitorCommand found locked or timed out commands', ['amount' => count($report)]);

        // the monitor endpoint is often exposed to external uptime checks: by default don't reveal
        // anything about the commands, never arguments / log paths
        $jsonArray = $this->monitorDetails
            ? $this->getCommandsAsArray($report->failedCommands, false)
            : ['FAILED' => count($report)];

        $response = new JsonResponse();
        try {
            $response->setContent(json_encode($jsonArray, JSON_THROW_ON_ERROR));
        } catch (\JsonException $e) {
            $this->logger->error('MonitorCommand failed', ['message' => $e->getMessage()]);
        }

        // StatusCode 417 (error)
        return $response->setStatusCode(Response::HTTP_EXPECTATION_FAILED);
    }

    /**
     * Translate cron expression.
     *
     * @return JsonResponse Status = 0 (ok)
     */
    public function translateCronExpression(string $cronExpression, string $lang = 'en'): JsonResponse
    {
        return $this->deprecated($this->translate($cronExpression, $lang), 'dukecity_command_scheduler_api_v2_cron_translate');
    }

    private function translate(string $cronExpression, string $lang): JsonResponse
    {
        // the locale is used as a directory name by the translator: never pass anything else (path traversal / file inclusion)
        if (!preg_match('/^'.self::CRON_LANG_REQUIREMENT.'$/D', $lang)) {
            $lang = 'en';
        }

        try {
            if (CronExpressionLib::isValidExpression($cronExpression)) {
                $msg = CronTranslator::translate($cronExpression, $lang);

                return new JsonResponse(['status' => 0, 'message' => $msg]);
            }

            $msg = 'Not a valid Cron-Expression';

            return new JsonResponse(['status' => -1, 'message' => $msg]);
        } catch (\Exception) {
            $msg = 'Could not translate Cron-Expression';
        }

        return new JsonResponse(['status' => -2, 'message' => $msg]);
    }

    /**
     * RFC 9745 / RFC 8288: mark a v1 response as deprecated and link its v2 successor.
     */
    private function deprecated(JsonResponse $response, string $successorRoute): JsonResponse
    {
        $response->headers->set('Deprecation', self::DEPRECATION);

        // the router is only available in the container (not for a controller instantiated by hand)
        if (isset($this->container)) {
            $response->headers->set('Link', sprintf('<%s>; rel="successor-version"', $this->generateUrl($successorRoute)));
        }

        return $response;
    }
}
