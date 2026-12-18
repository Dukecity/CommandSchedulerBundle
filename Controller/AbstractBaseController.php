<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base of the bundle's controllers: access to the scheduled commands and the security headers of the GUI pages.
 *
 * @author Julien Guyon <julienguyon@hotmail.com>
 */
abstract class AbstractBaseController extends AbstractController
{
    public function __construct(protected readonly ScheduledCommandStore $store)
    {
    }

    protected function getStore(): ScheduledCommandStore
    {
        return $this->store;
    }

    /**
     * The GUI pages contain state-changing buttons (execute, delete, ...): never let other sites frame them
     * (clickjacking). Same-origin framing (e.g. an admin dashboard of the application) stays possible.
     * Headers already set by the application are kept.
     *
     * @param array<string, mixed> $parameters
     */
    protected function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        $response = parent::render($view, $parameters, $response);

        if (!$response->headers->has('X-Frame-Options')) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        if (!$response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'");
        }

        return $response;
    }
}
