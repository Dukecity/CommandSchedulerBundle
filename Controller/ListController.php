<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Class ListController.
 *
 * @author Julien Guyon <julienguyon@hotmail.com>
 */
class ListController extends AbstractBaseController
{
    /** CSRF token id shared by all state-changing list actions (toggle, remove, execute, unlock). */
    public const string CSRF_TOKEN_ID = 'dukecity_command_scheduler_action';

    /** @var class-string<ScheduledCommandInterface> */
    private string $scheduledCommandClass = ScheduledCommand::class;

    /**
     * @param class-string<ScheduledCommandInterface> $scheduledCommandClass
     */
    public function setScheduledCommandClass(string $scheduledCommandClass): void
    {
        $this->scheduledCommandClass = $scheduledCommandClass;
    }

    public function indexAction(): Response
    {
        $scheduledCommands = $this->getDoctrineManager()->getRepository(
            $this->scheduledCommandClass
        )->findAll();
        // )->findAllSortedByNextRuntime();

        $tags = array_values(array_unique(array_merge([], ...array_map(
            static fn (ScheduledCommandInterface $command): array => $command->getTags(),
            $scheduledCommands
        ))));
        natcasesort($tags);

        return $this->render(
            '@DukecityCommandScheduler/List/index.html.twig',
            ['scheduledCommands' => $scheduledCommands, 'tags' => array_values($tags)]
        );
    }

    public function removeAction(int $id, Request $request): RedirectResponse
    {
        $scheduledCommand = $this->findScheduledCommand($id, $request);

        $entityManager = $this->getDoctrineManager();
        $entityManager->remove($scheduledCommand);
        $entityManager->flush();

        // Add a flash message and do a redirect to the list
        $this->addFlash('success', $this->translator->trans('flash.deleted', [], 'DukecityCommandScheduler'));

        return $this->redirectToRoute('dukecity_command_scheduler_list');
    }

    /**
     * Toggle enabled/disabled.
     */
    public function toggleAction(int $id, Request $request): RedirectResponse
    {
        $scheduledCommand = $this->findScheduledCommand($id, $request);
        $scheduledCommand->setDisabled(!$scheduledCommand->isDisabled());
        $this->getDoctrineManager()->flush();

        return $this->redirectToRoute('dukecity_command_scheduler_list');
    }

    public function executeAction(int $id, Request $request): RedirectResponse
    {
        $scheduledCommand = $this->findScheduledCommand($id, $request);
        $scheduledCommand->setExecuteImmediately(true);
        $this->getDoctrineManager()->flush();

        // Add a flash message and do a redirect to the list
        $this->addFlash('success', $this->translator->trans('flash.execute', ['%name%' => $scheduledCommand->getName()], 'DukecityCommandScheduler'));

        return $this->redirectToReferer($request);
    }

    public function unlockAction(int $id, Request $request): RedirectResponse
    {
        $scheduledCommand = $this->findScheduledCommand($id, $request);
        $scheduledCommand->setLocked(false);
        $this->getDoctrineManager()->flush();

        // Add a flash message and do a redirect to the list
        $this->addFlash('success', $this->translator->trans('flash.unlocked', [], 'DukecityCommandScheduler'));

        return $this->redirectToReferer($request);
    }

    /**
     * Validates the CSRF token and loads the command, or fails with 403 / 404.
     */
    private function findScheduledCommand(int $id, Request $request): ScheduledCommandInterface
    {
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->getPayload()->get('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $scheduledCommand = $this->getDoctrineManager()->getRepository($this->scheduledCommandClass)->find($id);

        if (!$scheduledCommand instanceof ScheduledCommandInterface) {
            throw $this->createNotFoundException(sprintf('Scheduled command "%d" not found.', $id));
        }

        return $scheduledCommand;
    }

    /**
     * Redirect back to a local path given by "referer", falling back to the list.
     * Only local absolute paths are accepted to prevent open redirects
     * (e.g. "@evil.com", ".evil.com", "//evil.com" or "/\evil.com").
     */
    private function redirectToReferer(Request $request): RedirectResponse
    {
        $referer = $request->query->get('referer');

        if (is_string($referer)
            && preg_match('#^/(?![/\\\\])#', $referer)
            && !preg_match('/[\x00-\x1f\x7f]/', $referer)
        ) {
            // relative: never build the target from the (spoofable) Host header
            return $this->redirect($referer);
        }

        return $this->redirectToRoute('dukecity_command_scheduler_list');
    }
}
