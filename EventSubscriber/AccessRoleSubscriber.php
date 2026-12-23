<?php

namespace Dukecity\CommandSchedulerBundle\EventSubscriber;

use Dukecity\CommandSchedulerBundle\Controller\AbstractBaseController;
use Dukecity\CommandSchedulerBundle\Controller\ApiController;
use Dukecity\CommandSchedulerBundle\Controller\ApiV2Controller;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Option "access_role": every page and API endpoint of the bundle requires this role, in addition to (or instead of)
 * an access_control rule of the application. Without such a rule anyone could schedule commands and read their
 * arguments.
 *
 * The monitor endpoints (/command-scheduler/monitor, /command-scheduler/api/v2/monitor) are exempt: it is meant for external uptime checks and reveals
 * only the number of failed commands (see "monitor_endpoint_details").
 */
final class AccessRoleSubscriber implements EventSubscriberInterface
{
    /**
     * @param string|null $role option "access_role", null: no check by the bundle
     */
    public function __construct(
        private readonly ?string $role = null,
        private readonly ?AuthorizationCheckerInterface $authorizationChecker = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onKernelController',
        ];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        if (null === $this->role) {
            return;
        }

        $controller = $event->getController();

        if (!is_array($controller) || !$controller[0] instanceof AbstractBaseController) {
            return;
        }

        if (($controller[0] instanceof ApiController && 'monitorAction' === $controller[1])
            || ($controller[0] instanceof ApiV2Controller && 'monitor' === $controller[1])) {
            return;
        }

        if (null === $this->authorizationChecker) {
            throw new \LogicException('The option "dukecity_command_scheduler.access_role" requires symfony/security-bundle with a firewall covering /command-scheduler.');
        }

        if (!$this->authorizationChecker->isGranted($this->role)) {
            // the firewall turns it into a login (anonymous) or a 403 (authenticated without the role)
            $exception = new AccessDeniedException(sprintf('The command scheduler requires the role "%s".', $this->role));
            $exception->setAttributes([$this->role]);

            throw $exception;
        }
    }
}
