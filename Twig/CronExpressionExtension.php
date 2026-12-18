<?php

namespace Dukecity\CommandSchedulerBundle\Twig;

use Lorisleiva\CronTranslator\CronTranslator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * {{ command.cronExpression|cron_translate }}: the cron expression in words (display only, not part of the entity).
 */
final class CronExpressionExtension extends AbstractExtension
{
    public const string TRANSLATION_ERROR = 'error: could not translate cron expression';

    public function getFilters(): array
    {
        return [
            new TwigFilter('cron_translate', self::translate(...)),
        ];
    }

    public static function translate(string $cronExpression, string $locale = 'en'): string
    {
        try {
            return CronTranslator::translate($cronExpression, $locale);
        } catch (\Throwable) {
            return self::TRANSLATION_ERROR;
        }
    }
}
