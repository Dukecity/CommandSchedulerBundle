<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Doctrine\Persistence\ObjectManager;
use Symfony\Bridge\Doctrine\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface as ContractsTranslatorInterface;

/**
 * Class BaseController.
 *
 * @author Julien Guyon <julienguyon@hotmail.com>
 */
abstract class AbstractBaseController extends AbstractController
{
    private string $managerName;
    private ManagerRegistry $managerRegistry;

    public function setManagerRegistry(ManagerRegistry $managerRegistry): void
    {
        $this->managerRegistry = $managerRegistry;
    }

    protected ContractsTranslatorInterface $translator;

    public function setManagerName(string $managerName): void
    {
        $this->managerName = $managerName;
    }

    public function getManagerName(): string
    {
        return $this->managerName;
    }

    public function setTranslator(ContractsTranslatorInterface $translator): void
    {
        $this->translator = $translator;
    }

    protected function getDoctrineManager(): ObjectManager
    {
        return $this->managerRegistry->getManager($this->managerName);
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
