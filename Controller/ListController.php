<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Service\ExecutionHistory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandLocker;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Class ListController.
 *
 * @author Julien Guyon <julienguyon@hotmail.com>
 */
class ListController extends AbstractBaseController
{
    /** CSRF token id shared by all state-changing list actions (toggle, remove, execute, unlock). */
    public const string CSRF_TOKEN_ID = 'dukecity_command_scheduler_action';

    /** Executions shown on the history page. */
    public const int HISTORY_LIMIT = 100;

    public function __construct(
        ScheduledCommandStore $store,
        private readonly ScheduledCommandLocker $locker,
        private readonly TranslatorInterface $translator,
        private readonly ?ExecutionHistory $history = null,
    ) {
        parent::__construct($store);
    }

    public function indexAction(): Response
    {
        $scheduledCommands = $this->getStore()->findAll();

        $tags = array_values(array_unique(array_merge([], ...array_map(
            static fn (ScheduledCommandInterface $command): array => $command->getTags(),
            $scheduledCommands
        ))));
        natcasesort($tags);

        return $this->render(
            '@DukecityCommandScheduler/List/index.html.twig',
            [
                'scheduledCommands' => $scheduledCommands,
                'tags' => array_values($tags),
                'historyEnabled' => null !== $this->history,
            ]
        );
    }

    /**
     * The latest executions of a command (option "execution_history").
     */
    public function historyAction(int $id): Response
    {
        $scheduledCommand = $this->getStore()->find($id);

        if (null === $this->history || null === $scheduledCommand) {
            throw $this->createNotFoundException(sprintf('No execution history of scheduled command "%d".', $id));
        }

        return $this->render('@DukecityCommandScheduler/History/index.html.twig', [
            'scheduledCommand' => $scheduledCommand,
            'executions' => $this->history->findLatest($id, self::HISTORY_LIMIT),
        ]);
    }

    public function removeAction(int $id, Request $request): RedirectResponse
    {
        $scheduledCommand = $this->findScheduledCommand($id, $request);

        $this->getStore()->remove($scheduledCommand);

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
        $this->getStore()->flush();

        return $this->redirectToRoute('dukecity_command_scheduler_list');
    }

    public function executeAction(int $id, Request $request): RedirectResponse
    {
        $scheduledCommand = $this->findScheduledCommand($id, $request);

        // a disabled command is not run: the flag would stay and run it as soon as somebody enables it
        if ($scheduledCommand->isDisabled()) {
            $this->addFlash('error', $this->translator->trans('flash.executeDisabled', ['%name%' => $scheduledCommand->getName()], 'DukecityCommandScheduler'));

            return $this->redirectToReferer($request);
        }

        $scheduledCommand->setExecuteImmediately(true);
        $this->getStore()->flush();

        // Add a flash message and do a redirect to the list
        $this->addFlash('success', $this->translator->trans('flash.execute', ['%name%' => $scheduledCommand->getName()], 'DukecityCommandScheduler'));

        return $this->redirectToReferer($request);
    }

    public function unlockAction(int $id, Request $request): RedirectResponse
    {
        $scheduledCommand = $this->findScheduledCommand($id, $request);
        // an explicit action of the user: unlock without waiting for the lock timeout
        $this->locker->unlock($scheduledCommand);
        $this->getStore()->flush();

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

        $scheduledCommand = $this->getStore()->find($id);

        if (null === $scheduledCommand) {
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
