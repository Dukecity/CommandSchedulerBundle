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

    /**
     * @param string $locale e.g. "de", "pt_BR"; falls back to the language without the region, then to English
     */
    public static function translate(string $cronExpression, string $locale = 'en'): string
    {
        foreach (array_unique([...self::languages($locale), 'en']) as $language) {
            try {
                return CronTranslator::translate($cronExpression, $language);
            } catch (\Throwable) {
                // unknown language or invalid expression: cron-translator throws the same exception for both
            }
        }

        return self::TRANSLATION_ERROR;
    }

    /**
     * The languages to try for a locale, in the notation of cron-translator: "zh_TW" => ["zh-TW", "zh"].
     *
     * @internal
     *
     * @return list<string>
     */
    public static function languages(string $locale): array
    {
        // the language becomes part of an include path in cron-translator: never pass anything else
        if (!preg_match('/^([a-z]{2,3})(?:[-_]([a-z]{2,4}))?(?![a-z0-9])/i', $locale, $matches)) {
            return [];
        }

        $language = strtolower($matches[1]);
        $region = $matches[2] ?? '';

        return '' === $region ? [$language] : [$language.'-'.$region, $language];
    }
}
