<?php

namespace Dukecity\CommandSchedulerBundle\Twig;

use Dukecity\CommandSchedulerBundle\Schedule\CronSchedule;
use Lorisleiva\CronTranslator\CronTranslator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigTest;

/**
 * {{ command.cronExpression|cron_translate }}: the cron expression in words (display only, not part of the entity).
 * {% if command.cronExpression is valid_cron_expression %}: can the expression be scheduled (see CronSchedule::isValid()).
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

    public function getTests(): array
    {
        return [
            new TwigTest('valid_cron_expression', CronSchedule::isValid(...)),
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
