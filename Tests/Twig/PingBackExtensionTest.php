<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Twig;

use Dukecity\CommandSchedulerBundle\Twig\PingBackExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class PingBackExtensionTest extends TestCase
{
    public function testFilterRedactsTheUrl(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ url|redact_url }}']));
        $twig->addExtension(new PingBackExtension());

        $this->assertSame('https://hc-ping.com/***', $twig->render('t', ['url' => 'https://hc-ping.com/s3cret']));
        $this->assertSame('', $twig->render('t', ['url' => null]));
        $this->assertSame('', $twig->render('t', ['url' => '']));
    }
}
