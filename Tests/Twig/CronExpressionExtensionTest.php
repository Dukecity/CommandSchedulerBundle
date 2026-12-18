<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Twig;

use Dukecity\CommandSchedulerBundle\Twig\CronExpressionExtension;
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

    public function testInvalidExpressionIsNotAnError(): void
    {
        $this->assertSame(CronExpressionExtension::TRANSLATION_ERROR, CronExpressionExtension::translate('not a cron'));
    }
}
