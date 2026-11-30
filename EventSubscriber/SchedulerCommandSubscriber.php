<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandCreatedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandFailedEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandMonitorOkEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Dukecity\CommandSchedulerBundle\Notification\CronMonitorNotification;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SchedulerCommandSubscriber implements EventSubscriberInterface
{
    /**
     * @param string[] $monitor_mail
     */
    public function __construct(protected LoggerInterface $logger,
        protected EntityManagerInterface $em,
        protected ?HttpClientInterface $httpClient = null,
        protected ?NotifierInterface $notifier = null,
        private readonly array $monitor_mail = [],
        private readonly string $monitor_mail_subject = 'CronMonitor:',
        private readonly ?string $ping_back_provider = null,
        private readonly bool $ping_back = true,
        private readonly bool $ping_back_failed = true,
        private readonly bool $ping_back_allow_private_network = false,
    ) {
        $httpClient = $httpClient ?: (class_exists(HttpClient::class) ? HttpClient::create() : null);

        // Ping back URLs are user input: block requests to internal networks (SSRF) unless explicitly allowed
        if ($httpClient && !$this->ping_back_allow_private_network && class_exists(NoPrivateNetworkHttpClient::class)) {
            $httpClient = new NoPrivateNetworkHttpClient($httpClient);
        }

        $this->httpClient = $httpClient;
    }

    /**
     * {@inheritdoc}
     */
    public static function getSubscribedEvents(): array
    {
        return [
            SchedulerCommandCreatedEvent::class => ['onScheduledCommandCreated',        -10],
            SchedulerCommandFailedEvent::class => ['onScheduledCommandFailed',         20],
            SchedulerCommandMonitorOkEvent::class => ['onScheduledCommandMonitorOk',      20],
            SchedulerCommandPreExecutionEvent::class => ['onScheduledCommandPreExecution',   10],
            SchedulerCommandPostExecutionEvent::class => ['onScheduledCommandPostExecution',  30],
        ];
    }

    // TODO check if useful (could be handled by doctrine lifecycle events)
    public function onScheduledCommandCreated(SchedulerCommandCreatedEvent $event): void
    {
        $this->logger->info('ScheduledCommandCreated', ['name' => $event->getCommand()->getName()]);
    }

    public function onScheduledCommandFailed(SchedulerCommandFailedEvent $event): void
    {
        $this->notify(new CronMonitorNotification($event->getFailedCommands(), $this->monitor_mail_subject));

        $this->logger->warning('SchedulerCommandFailedEvent', ['details' => $event->getMessage()]);
    }

    /**
     * Option "send_ok": no command failed.
     */
    public function onScheduledCommandMonitorOk(SchedulerCommandMonitorOkEvent $event): void
    {
        $this->notify(new CronMonitorNotification([], $this->monitor_mail_subject));

        $this->logger->info('SchedulerCommandMonitorOkEvent', ['details' => $event->getMessage()]);
    }

    /**
     * Send the notification to the "monitor_mail" recipients. The notifier is optional.
     */
    private function notify(CronMonitorNotification $notification): void
    {
        if (!$this->notifier) {
            return;
        }

        $recipients = [];
        foreach ($this->monitor_mail as $mailaddress) {
            $recipients[] = new Recipient($mailaddress);
        }

        $this->notifier->send($notification, ...$recipients);
    }

    public function onScheduledCommandPreExecution(SchedulerCommandPreExecutionEvent $event): void
    {
        // var_dump('ScheduledCommandPreExecution');
        $this->logger->info('ScheduledCommandPreExecution', ['name' => $event->getCommand()->getName()]);
    }

    public function onScheduledCommandPostExecution(SchedulerCommandPostExecutionEvent $event): void
    {
        // var_dump('ScheduledCommandPostExecution');

        // success?
        if (0 === $event->getResult()) {
            $pingBackUrl = $event->getCommand()->getPingBackUrl();
            $check = $this->ping_back;
        } else {
            $pingBackUrl = $event->getCommand()->getPingBackFailedUrl();
            $check = $this->ping_back_failed;
        }

        // pingBack
        if ($check && $this->httpClient && $pingBackUrl) {
            // ping back URLs usually carry a secret token (path or query): never log them in full
            $loggedUrl = self::redactUrl($pingBackUrl);

            try {
                $response = $this->httpClient->request('POST', $pingBackUrl);

                if (200 === $response->getStatusCode()) {
                    // correct
                    $this->logger->debug('ScheduledCommand: PingBack success', [
                        'name' => $event->getCommand()->getName(),
                        'pingBackUrl' => $loggedUrl,
                    ]);
                } else {
                    $this->logger->error('ScheduledCommand: PingBack failed', [
                        'name' => $event->getCommand()->getName(),
                        'pingBackUrl' => $loggedUrl,
                        'statusCode' => $response->getStatusCode(),
                    ]);
                }
            } catch (\Exception $e) {
                // PingBackFailed
                $this->logger->error('ScheduledCommand: PingBack failed', [
                    'name' => $event->getCommand()->getName(),
                    'pingBackUrl' => $loggedUrl,
                    // HTTP client exceptions quote the full URL
                    'message' => str_replace($pingBackUrl, $loggedUrl, $e->getMessage()),
                ]);
            }
        }

        $this->logger->info('ScheduledCommandPostExecution', [
            'name' => $event->getCommand()->getName(),
            'result' => $event->getResult(),
            // "log" => $event->getLog(),
            'runtime' => $event->getRuntime()?->format('%S seconds'),
            // "exception" => $event->getException()?->getMessage() ?? null
        ]);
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
