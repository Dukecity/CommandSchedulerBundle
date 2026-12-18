<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * After an execution, POST to the "ping back URL" of the command (success) or its "ping back failed URL" (failure),
 * e.g. to a heartbeat service like healthchecks.io.
 *
 * The request runs inside scheduler:execute, before the next scheduled command: it is limited to $timeout seconds.
 */
class PingBackSubscriber implements EventSubscriberInterface
{
    public const float DEFAULT_TIMEOUT = 10.0;

    private ?HttpClientInterface $httpClient;

    /**
     * @param HttpClientInterface|null $httpClient          null: a default client if symfony/http-client is installed
     * @param bool                     $pingBack            option "ping_back": ping on success
     * @param bool                     $pingBackFailed      option "ping_back_failed": ping on failure
     * @param bool                     $allowPrivateNetwork option "ping_back_allow_private_network"
     * @param float                    $timeout             seconds for the whole request
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        ?HttpClientInterface $httpClient = null,
        private readonly bool $pingBack = true,
        private readonly bool $pingBackFailed = true,
        bool $allowPrivateNetwork = false,
        private readonly float $timeout = self::DEFAULT_TIMEOUT,
    ) {
        $httpClient ??= class_exists(HttpClient::class) ? HttpClient::create() : null;

        // Ping back URLs are user input: block requests to internal networks (SSRF) unless explicitly allowed
        if (null !== $httpClient && !$allowPrivateNetwork && class_exists(NoPrivateNetworkHttpClient::class)) {
            $httpClient = new NoPrivateNetworkHttpClient($httpClient);
        }

        $this->httpClient = $httpClient;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SchedulerCommandPostExecutionEvent::class => ['onScheduledCommandPostExecution', 30],
        ];
    }

    public function onScheduledCommandPostExecution(SchedulerCommandPostExecutionEvent $event): void
    {
        $command = $event->getCommand();

        [$pingBackUrl, $enabled] = 0 === $event->getResult()
            ? [$command->getPingBackUrl(), $this->pingBack]
            : [$command->getPingBackFailedUrl(), $this->pingBackFailed];

        if (!$enabled || null === $this->httpClient || null === $pingBackUrl || '' === $pingBackUrl) {
            return;
        }

        // ping back URLs usually carry a secret token (path or query): never log them in full
        $loggedUrl = self::redactUrl($pingBackUrl);

        try {
            $response = $this->httpClient->request('POST', $pingBackUrl, [
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
            ]);
            $statusCode = $response->getStatusCode();

            if (200 === $statusCode) {
                $this->logger->debug('ScheduledCommand: PingBack success', [
                    'name' => $command->getName(),
                    'pingBackUrl' => $loggedUrl,
                ]);
            } else {
                $this->logger->error('ScheduledCommand: PingBack failed', [
                    'name' => $command->getName(),
                    'pingBackUrl' => $loggedUrl,
                    'statusCode' => $statusCode,
                ]);
            }
        } catch (\Exception $e) {
            $this->logger->error('ScheduledCommand: PingBack failed', [
                'name' => $command->getName(),
                'pingBackUrl' => $loggedUrl,
                // HTTP client exceptions quote the full URL
                'message' => str_replace($pingBackUrl, $loggedUrl, $e->getMessage()),
            ]);
        }
    }

    /**
     * Reduce a URL to scheme, host and port: path, query, fragment and credentials may contain secrets
     * (e.g. "https://hc-ping.com/<uuid>", "https://example.com/ping?token=...").
     */
    public static function redactUrl(string $url): string
    {
        $parts = parse_url($url);

        if (false === $parts || !isset($parts['host'])) {
            return '[invalid url]';
        }

        $host = str_contains($parts['host'], ':') && !str_starts_with($parts['host'], '[') ? '['.$parts['host'].']' : $parts['host'];
        $redacted = ($parts['scheme'] ?? 'http').'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');

        $hasSecretParts = isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && '' !== trim($parts['path'], '/'));

        return $hasSecretParts ? $redacted.'/***' : $redacted;
    }
}
