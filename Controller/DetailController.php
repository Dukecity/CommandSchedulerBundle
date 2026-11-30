<?php

namespace Dukecity\CommandSchedulerBundle\Controller;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Form\Type\ScheduledCommandType;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\OptionsResolver\Exception\UndefinedOptionsException;

/**
 * Class DetailController.
 *
 * @author  Julien Guyon <julienguyon@hotmail.com>
 */
class DetailController extends AbstractBaseController
{
    /** CSRF token id of the create / edit form. */
    public const string CSRF_TOKEN_ID = 'dukecity_command_scheduler_detail';

    /** @var class-string<ScheduledCommandInterface> */
    private string $scheduledCommandClass = ScheduledCommand::class;
    private ScheduledCommandFactory $scheduledCommandFactory;

    /**
     * @param class-string<ScheduledCommandInterface> $scheduledCommandClass
     */
    public function setScheduledCommandClass(string $scheduledCommandClass): void
    {
        $this->scheduledCommandClass = $scheduledCommandClass;
    }

    public function setScheduledCommandFactory(ScheduledCommandFactory $scheduledCommandFactory): void
    {
        $this->scheduledCommandFactory = $scheduledCommandFactory;
    }

    /**
     * Handle display of new/existing ScheduledCommand object.
     */
    public function edit(Request $request, ?int $id = null): Response
    {
        $validationGroups = [];
        $scheduledCommand = $id ? $this->getDoctrineManager()->getRepository($this->scheduledCommandClass)->find($id) : null;
        if (!$scheduledCommand) {
            $scheduledCommand = $this->scheduledCommandFactory->create();
            $validationGroups[] = 'new';
        }

        $form = $this->createDetailForm($scheduledCommand, $validationGroups);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // check if we have an xml-read error for commands
            if ('error' === $scheduledCommand->getCommand()) {
                $this->addFlash('error', 'ERROR: please check php bin/console list --format=xml');

                return $this->redirectToRoute('dukecity_command_scheduler_list');
            }

            $em = $this->getDoctrineManager();
            $em->persist($scheduledCommand);
            $em->flush();

            // Add a flash message and do a redirect to the list
            $this->addFlash('success', $this->translator->trans('flash.success', [], 'DukecityCommandScheduler'));

            return $this->redirectToRoute('dukecity_command_scheduler_list');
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
