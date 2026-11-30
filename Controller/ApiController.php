<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Cron\CronExpression as CronExpressionLib;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandQueryService;
use Lorisleiva\CronTranslator\CronTranslator;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class ApiController.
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

    /** Seconds after which a locked command is reported as timed out, false: never. */
    private int|false $lockTimeout = false;
    private LoggerInterface $logger;
    private CommandParser $commandParser;
    /** @var class-string<ScheduledCommandInterface> */
    private string $scheduledCommandClass = ScheduledCommand::class;
    private ScheduledCommandQueryService $queryService;
    private bool $monitorDetails = false;

    public function setLockTimeout(int|false $lockTimeout): void
    {
        $this->lockTimeout = $lockTimeout;
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function setCommandParser(CommandParser $commandParser): void
    {
        $this->commandParser = $commandParser;
    }

    /**
     * @param class-string<ScheduledCommandInterface> $scheduledCommandClass
     */
    public function setScheduledCommandClass(string $scheduledCommandClass): void
    {
        $this->scheduledCommandClass = $scheduledCommandClass;
    }

    public function setQueryService(ScheduledCommandQueryService $queryService): void
    {
        $this->queryService = $queryService;
    }

    /**
     * Option "monitor_endpoint_details": the monitor endpoint lists the failed commands instead of only counting them.
     */
    public function setMonitorDetails(bool $monitorDetails): void
    {
        $this->monitorDetails = $monitorDetails;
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
                'B_LOCKED' => $command->getLocked(),
                'DH_LAST_EXECUTION' => $command->getLastExecution(),
                'DH_NEXT_EXECUTION' => $command->getNextRunDate(),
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
            return $this->json($this->commandParser->getCommands());
        } catch (\Exception $e) {
            $this->logger->error('Get Console Commands by API failed', ['message' => $e->getMessage()]);
        }

        // StatusCode 417 (error)
        return $this->json([], Response::HTTP_EXPECTATION_FAILED);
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
        $commands = $this->getDoctrineManager()
            ->getRepository($this->scheduledCommandClass)
            ->findAll();

        return $this->json($this->getCommandsAsArray($commands));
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
        $failedCommands = $this->queryService->findFailedAndTimeoutCommands($this->lockTimeout);

        // the monitor endpoint is often exposed to external uptime checks: by default don't reveal
        // anything about the commands, never arguments / log paths
        $jsonArray = $this->monitorDetails
            ? $this->getCommandsAsArray($failedCommands, false)
            : ['FAILED' => count($failedCommands)];

        if (count($failedCommands) > 0) {
            $this->logger->debug(
                'MonitorCommand found locked or timed out commands',
                ['amount' => count($failedCommands)]
            );
        } else {
            // HTTP_OK: no failed or timeout commands
            return new JsonResponse();
        }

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
}
