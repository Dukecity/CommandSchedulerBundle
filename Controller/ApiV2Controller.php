<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Cron\CronExpression as CronExpressionLib;
use Dukecity\CommandSchedulerBundle\Entity\History\ScheduledCommandExecution;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Dukecity\CommandSchedulerBundle\Service\SchedulerMonitor;
use Dukecity\CommandSchedulerBundle\Twig\CronExpressionExtension;
use Lorisleiva\CronTranslator\CronTranslator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * JSON API v2 (/command-scheduler/api/v2/...), read only.
 *
 * - resources are wrapped in "data", field names are snake_case, dates ISO 8601 (or null)
 * - errors are RFC 9457 problem details (application/problem+json) with the matching HTTP status
 * - ping back URLs (which usually contain a secret token) are never returned
 */
class ApiV2Controller extends AbstractBaseController
{
    public const int DEFAULT_EXECUTION_LIMIT = 20;
    public const int MAX_EXECUTION_LIMIT = 500;

    /**
     * Allowed "lang" values of the cron translation: a language code with an optional region ("en", "zh-TW", "pt_BR").
     * The value becomes part of an include path in lorisleiva/cron-translator, so it must never contain path characters.
     */
    public const string CRON_LANG_REQUIREMENT = '[a-zA-Z]{2,3}(?:[-_][a-zA-Z]{2,4})?';

    /**
     * @param bool $monitorDetails option "monitor_endpoint_details": the monitor lists the failed commands
     */
    public function __construct(
        ScheduledCommandStore $store,
        private readonly CommandParser $commandParser,
        private readonly LoggerInterface $logger,
        private readonly SchedulerMonitor $monitor,
        private readonly ?ExecutionHistory $history = null,
        private readonly bool $monitorDetails = false,
    ) {
        parent::__construct($store);
    }

    /**
     * GET /commands[?tag=billing]: all scheduled commands, enabled first, then by priority.
     */
    public function listCommands(Request $request): JsonResponse
    {
        $commands = $this->getStore()->findAll();

        $tag = $request->query->get('tag');
        if (is_string($tag) && '' !== $tag) {
            $commands = array_values(array_filter($commands, static fn (ScheduledCommandInterface $command): bool => $command->hasTag($tag)));
        }

        return new JsonResponse(['data' => array_map($this->normalizeCommand(...), $commands)]);
    }

    /**
     * GET /commands/{id}.
     */
    public function getCommand(int $id): JsonResponse
    {
        $command = $this->getStore()->find($id);

        if (null === $command) {
            return $this->problem(Response::HTTP_NOT_FOUND, sprintf('Scheduled command %d not found.', $id));
        }

        return new JsonResponse(['data' => $this->normalizeCommand($command)]);
    }

    /**
     * GET /commands/{id}/executions[?limit=20]: the latest executions, newest first (option "execution_history").
     */
    public function listExecutions(int $id, Request $request): JsonResponse
    {
        if (null === $this->history) {
            return $this->problem(Response::HTTP_NOT_FOUND, 'The execution history is disabled (option "execution_history").');
        }

        if (null === $this->getStore()->find($id)) {
            return $this->problem(Response::HTTP_NOT_FOUND, sprintf('Scheduled command %d not found.', $id));
        }

        $limit = $request->query->getString('limit', (string) self::DEFAULT_EXECUTION_LIMIT);
        if (!ctype_digit($limit) || (int) $limit < 1 || (int) $limit > self::MAX_EXECUTION_LIMIT) {
            return $this->problem(Response::HTTP_BAD_REQUEST, sprintf('"limit" must be a number from 1 to %d.', self::MAX_EXECUTION_LIMIT));
        }

        return new JsonResponse([
            'data' => array_map($this->normalizeExecution(...), $this->history->findLatest($id, (int) $limit)),
        ]);
    }

    /**
     * GET /monitor: 200 if every enabled command succeeded and no lock timed out, otherwise 503.
     * Only the number of failed commands, unless "monitor_endpoint_details" is enabled (never arguments or log files).
     */
    public function monitor(): JsonResponse
    {
        $report = $this->monitor->check();

        $data = [
            'status' => $report->isHealthy() ? 'ok' : 'failed',
            'failed' => count($report),
            'checked_at' => $report->checkedAt->format(\DateTimeInterface::ATOM),
        ];

        if ($this->monitorDetails) {
            $data['commands'] = array_map(
                static fn (ScheduledCommandInterface $command): array => [
                    'id' => $command->getId(),
                    'name' => $command->getName(),
                    'command' => $command->getCommand(),
                    'tags' => $command->getTags(),
                    'reason' => $report->reasonOf($command)->value,
                    'last_return_code' => $command->getLastReturnCode(),
                    'last_execution' => self::date($command->getLastExecution()),
                ],
                $report->failedCommands
            );
        }

        $response = new JsonResponse($data, $report->isHealthy() ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE);
        // health checks must never see a cached state
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * GET /console-commands: the allowed console commands, grouped by namespace.
     */
    public function listConsoleCommands(): JsonResponse
    {
        $groups = array_map(
            static fn (array $commands): array => array_values($commands),
            $this->commandParser->getCommands()
        );

        return new JsonResponse(['data' => $groups]);
    }

    /**
     * GET /console-commands/details[?names=cache:clear,about]: definition (arguments, options) of allowed commands,
     * of all allowed commands without "names". Unknown or not allowed names are left out.
     */
    public function consoleCommandDetails(Request $request): JsonResponse
    {
        $names = $request->query->get('names');

        try {
            $details = is_string($names) && '' !== $names
                ? $this->commandParser->getCommandDetails(array_map('trim', explode(',', $names)))
                : $this->commandParser->getAllowedCommandDetails();
        } catch (CommandNotFoundException) {
            return $this->problem(Response::HTTP_NOT_FOUND, 'None of the console commands exists or is allowed.');
        } catch (\Throwable $e) {
            $this->logger->error('API v2: console command details failed', ['message' => $e->getMessage()]);

            return $this->problem(Response::HTTP_INTERNAL_SERVER_ERROR, 'The console command details could not be read.');
        }

        return new JsonResponse(['data' => $details]);
    }

    /**
     * GET /cron-expressions/translate?expression=...&lang=en: human readable description of a cron expression.
     *
     * A region without its own translation falls back to the language ("pt_BR" => "pt"), "lang" in the response is the
     * language of the description. There is no fallback to English: an unknown language is an error (422).
     */
    public function translateCronExpression(Request $request): JsonResponse
    {
        $expression = $request->query->get('expression');
        $lang = $request->query->getString('lang', 'en');

        if (!is_string($expression) || '' === trim($expression)) {
            return $this->problem(Response::HTTP_BAD_REQUEST, '"expression" is required.');
        }

        // the language becomes part of an include path in lorisleiva/cron-translator: never pass anything else
        if (!preg_match('/^'.self::CRON_LANG_REQUIREMENT.'$/D', $lang)) {
            return $this->problem(Response::HTTP_BAD_REQUEST, '"lang" must be a language code, e.g. "en" or "pt_BR".');
        }

        if (!CronExpressionLib::isValidExpression($expression)) {
            return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, sprintf('"%s" is not a valid cron expression.', $expression));
        }

        $message = '';
        foreach (CronExpressionExtension::languages($lang) as $language) {
            try {
                $description = CronTranslator::translate($expression, $language);

                return new JsonResponse(['data' => ['expression' => $expression, 'lang' => $language, 'description' => $description]]);
            } catch (\Throwable $e) {
                $message = $e->getMessage();
            }
        }

        $this->logger->notice('API v2: cron expression could not be translated', ['expression' => $expression, 'lang' => $lang, 'message' => $message]);

        return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, sprintf('"%s" could not be translated.', $expression));
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeCommand(ScheduledCommandInterface $command): array
    {
        // null for an invalid schedule (see "invalid_schedule"), a disabled or a running command
        $nextExecution = $command->getNextRunDate();

        return [
            'id' => $command->getId(),
            'name' => $command->getName(),
            'command' => $command->getCommand(),
            'arguments' => $command->getArguments(),
            'cron_expression' => $command->getCronExpression(),
            'priority' => $command->getPriority(),
            'enabled' => !$command->isDisabled(),
            'locked' => $command->isLocked(),
            'execute_immediately' => $command->isExecuteImmediately(),
            'last_execution' => self::date($command->getLastExecution()),
            'last_return_code' => $command->getLastReturnCode(),
            'next_execution' => self::date($nextExecution),
            // the cron expression is invalid or never matches a date: the command never runs
            'invalid_schedule' => !CronSchedule::isValid($command->getCronExpression()),
            'log_file' => $command->getLogFile(),
            'timeout' => $command->getTimeout(),
            'catch_up' => $command->isCatchUp(),
            'retries' => $command->getRetries(),
            'retry_delay' => $command->getRetryDelay(),
            'retry_count' => $command->getRetryCount(),
            'retry_at' => self::date($command->getRetryAt()),
            'defined_in_code' => $command->isDefinedInCode(),
            'tags' => $command->getTags(),
            'notes' => $command->getNotes(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeExecution(ScheduledCommandExecution $execution): array
    {
        return [
            'id' => $execution->getId(),
            'started_at' => self::date($execution->getStartedAt()),
            'finished_at' => self::date($execution->getFinishedAt()),
            'duration' => round($execution->getDuration(), 3),
            'status' => $execution->getStatus()->value,
            'return_code' => $execution->getReturnCode(),
            'message' => $execution->getMessage(),
            'hostname' => $execution->getHostname(),
            'output' => $execution->getOutput(),
        ];
    }

    private static function date(?\DateTimeInterface $date): ?string
    {
        return $date?->format(\DateTimeInterface::ATOM);
    }

    /**
     * RFC 9457 problem details.
     */
    private function problem(int $status, string $detail): JsonResponse
    {
        return new JsonResponse(
            ['type' => 'about:blank', 'title' => Response::$statusTexts[$status] ?? 'Error', 'status' => $status, 'detail' => $detail],
            $status,
            ['Content-Type' => 'application/problem+json']
        );
    }
}
