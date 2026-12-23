<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Twig;

use Dukecity\CommandSchedulerBundle\Twig\CronExpressionExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class CronExpressionExtensionTest extends TestCase
{
    public function testFilterTranslatesTheCronExpression(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ expression|cron_translate }}']));
        $twig->addExtension(new CronExpressionExtension());

        $this->assertSame('Every minute', $twig->render('t', ['expression' => '* * * * *']));
    }

    #[DataProvider('locales')]
    public function testTranslatesToTheLocaleWithFallback(string $locale, string $expected): void
    {
        $this->assertSame($expected, CronExpressionExtension::translate('* * * * *', $locale));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'language' => ['de', 'Jede Minute'];
        yield 'region falls back to the language' => ['pt_BR', 'Todos os minutos'];
        yield 'region with a hyphen' => ['de-AT', 'Jede Minute'];
        yield 'unknown language falls back to English' => ['xx', 'Every minute'];
        yield 'no locale' => ['', 'Every minute'];
        yield 'path characters' => ['../de', 'Every minute'];
    }

    public function testInvalidExpressionIsNotAnError(): void
    {
        $this->assertSame(CronExpressionExtension::TRANSLATION_ERROR, CronExpressionExtension::translate('not a cron'));
    }
}
