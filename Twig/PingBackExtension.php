<?php

namespace Dukecity\CommandSchedulerBundle\Twig;

use Dukecity\CommandSchedulerBundle\PingBack\PingBackSender;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * {{ command.pingBackUrl|redact_url }}: scheme, host and port only, path and query usually contain a secret token.
 */
final class PingBackExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('redact_url', self::redactUrl(...)),
        ];
    }

    public static function redactUrl(?string $url): string
    {
        return null === $url || '' === $url ? '' : PingBackSender::redactUrl($url);
    }
}
