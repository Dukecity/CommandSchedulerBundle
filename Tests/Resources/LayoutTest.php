<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Resources;

use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

/**
 * The layout renders no inline script, unless a template override fills the javascript block.
 */
class LayoutTest extends KernelTestCase
{
    use TypedTestHelpers;

    private function render(string $template): string
    {
        self::bootKernel();

        $request = Request::create('/command-scheduler/list');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::service(RequestStack::class)->push($request);

        $twig = self::service(Environment::class, 'twig');

        return $twig->createTemplate($template)->render();
    }

    public function testNoInlineScriptByDefault(): void
    {
        $html = $this->render('{% extends "@DukecityCommandScheduler/layout.html.twig" %}');

        $this->assertStringContainsString('js/confirm.js', $html);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/', $html);
    }

    public function testOverrideCanStillUseTheJavascriptBlock(): void
    {
        $html = $this->render('{% extends "@DukecityCommandScheduler/layout.html.twig" %}{% block javascript %}window.overridden = 1 < 2;{% endblock %}');

        $this->assertStringContainsString('<script type="text/javascript">window.overridden = 1 < 2;</script>', $html);
    }
}
