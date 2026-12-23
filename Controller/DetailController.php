<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Exception\InvalidScheduledCommandException;
use Dukecity\CommandSchedulerBundle\Form\Type\ScheduledCommandType;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\OptionsResolver\Exception\UndefinedOptionsException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Class DetailController.
 *
 * @author  Julien Guyon <julienguyon@hotmail.com>
 */
class DetailController extends AbstractBaseController
{
    /** CSRF token id of the create / edit form. */
    public const string CSRF_TOKEN_ID = 'dukecity_command_scheduler_detail';

    public function __construct(
        ScheduledCommandStore $store,
        private readonly ScheduledCommandFactory $scheduledCommandFactory,
        private readonly ScheduledCommandManager $scheduledCommandManager,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct($store);
    }

    /**
     * Handle display of new/existing ScheduledCommand object.
     */
    public function edit(Request $request, ?int $id = null): Response
    {
        // the "new" group (unique name of the bundle entity) adds to the entity constraints, it doesn't replace them
        $validationGroups = ['Default'];

        if (null !== $id) {
            // an unknown id is an error, not a "new" form: saving it would create another command
            $scheduledCommand = $this->getStore()->find($id)
                ?? throw $this->createNotFoundException(sprintf('Scheduled command "%d" not found.', $id));
        } else {
            $scheduledCommand = $this->scheduledCommandFactory->create();
            $validationGroups[] = 'new';
        }

        $form = $this->createDetailForm($scheduledCommand, $validationGroups);
        // before handleRequest(): the stored values, not the submitted ones
        $storedFingerprint = null === $id ? null : ScheduledCommandType::fingerprint($scheduledCommand);
        $form->handleRequest($request);

        // somebody else (GUI, CLI, the scheduler) changed the command while the form was open: saving the form would
        // silently undo that change, e.g. enable a command that was just disabled
        if ($form->isSubmitted() && null !== $storedFingerprint && $form->get('fingerprint')->getData() !== $storedFingerprint) {
            $form->addError(new FormError($this->translator->trans('detail.changedMeanwhile', [], 'DukecityCommandScheduler')));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            // check if we have an xml-read error for commands
            if ('error' === $scheduledCommand->getCommand()) {
                $this->addFlash('error', 'ERROR: please check php bin/console list --format=xml');

                return $this->redirectToRoute('dukecity_command_scheduler_list');
            }

            try {
                if (null === $scheduledCommand->getId()) {
                    $this->scheduledCommandManager->create($scheduledCommand);
                } else {
                    $this->scheduledCommandManager->update($scheduledCommand);
                }

                // Add a flash message and do a redirect to the list
                $this->addFlash('success', $this->translator->trans('flash.success', [], 'DukecityCommandScheduler'));

                return $this->redirectToRoute('dukecity_command_scheduler_list');
            } catch (InvalidScheduledCommandException $e) {
                // checks beyond the form constraints, e.g. a duplicate name of a custom entity
                foreach ($e->getViolations() as $violation) {
                    $field = $violation->getPropertyPath();
                    ($form->has($field) ? $form->get($field) : $form)->addError(new FormError((string) $violation->getMessage()));
                }
            }
        }

        return $this->render(
            '@DukecityCommandScheduler/Detail/index.html.twig',
            ['scheduledCommandForm' => $form->createView()]
        );
    }

    /**
     * The form schedules commands to run on the server: CSRF protection is mandatory, even if it is disabled
     * globally (framework.form.csrf_protection). Without the CSRF form extension, fail instead of accepting
     * unprotected submissions.
     *
     * @param string[] $validationGroups
     */
    private function createDetailForm(ScheduledCommandInterface $scheduledCommand, array $validationGroups): FormInterface
    {
        try {
            return $this->createForm(ScheduledCommandType::class, $scheduledCommand, [
                'validation_groups' => $validationGroups,
                'csrf_protection' => true,
                'csrf_token_id' => self::CSRF_TOKEN_ID,
            ]);
        } catch (UndefinedOptionsException $e) {
            throw new \LogicException('The command scheduler form requires CSRF protection: install "symfony/security-csrf" and enable "framework.csrf_protection".', 0, $e);
        }
    }
}
