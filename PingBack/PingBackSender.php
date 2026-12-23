<?php

namespace Dukecity\CommandSchedulerBundle\PingBack;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * POSTs to a ping back URL (e.g. a heartbeat service like healthchecks.io): right after the execution
 * (PingBackSubscriber) or later by a Messenger worker (option "ping_back_async", PingBackMessageHandler).
 */
class PingBackSender
{
    public const float DEFAULT_TIMEOUT = 10.0;

    private ?HttpClientInterface $httpClient;

    /**
     * @param HttpClientInterface|null $httpClient          null: a default client if symfony/http-client is installed
     * @param bool                     $allowPrivateNetwork option "ping_back_allow_private_network"
     * @param float                    $timeout             seconds for the whole request
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        ?HttpClientInterface $httpClient = null,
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

    /**
     * POST to the URL. Failures (status not 200, network error) are logged with the URL redacted.
     *
     * @param string $name the scheduled command, for the log
     *
     * @return bool false if the request failed (or no HTTP client is available)
     */
    public function send(string $name, string $url): bool
    {
        if (null === $this->httpClient) {
            return false;
        }

        // ping back URLs usually carry a secret token (path or query): never log them in full
        $loggedUrl = self::redactUrl($url);

        try {
            $response = $this->httpClient->request('POST', $url, [
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
            ]);
            $statusCode = $response->getStatusCode();

            if (200 === $statusCode) {
                $this->logger->debug('ScheduledCommand: PingBack success', [
                    'name' => $name,
                    'pingBackUrl' => $loggedUrl,
                ]);

                return true;
            }

            $this->logger->error('ScheduledCommand: PingBack failed', [
                'name' => $name,
                'pingBackUrl' => $loggedUrl,
                'statusCode' => $statusCode,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('ScheduledCommand: PingBack failed', [
                'name' => $name,
                'pingBackUrl' => $loggedUrl,
                'message' => self::redactMessage($e->getMessage(), $url),
            ]);
        }

        return false;
    }

    /**
     * HTTP client exceptions quote the full URL, usually normalized (e.g. "%7E" => "~", "host?a" => "host/?a"):
     * redact every URL of the message, not only the exact one.
     */
    private static function redactMessage(string $message, string $url): string
    {
        return (string) preg_replace_callback(
            '~[a-z][a-z0-9+.-]*://[^\s"]+~i',
            static fn (array $matches): string => self::redactUrl($matches[0]),
            str_replace($url, self::redactUrl($url), $message),
        );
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
