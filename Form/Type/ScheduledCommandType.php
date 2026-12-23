<?php

namespace Dukecity\CommandSchedulerBundle\Form\Type;

use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Class ScheduledCommandType.
 *
 * @author  Julien Guyon <julienguyon@hotmail.com>
 */
class ScheduledCommandType extends AbstractType
{
    /**
     * @param class-string<ScheduledCommandInterface> $scheduledCommandClass
     */
    public function __construct(
        private readonly string $scheduledCommandClass,
    ) {
    }

    /**
     * A hash of the values the form edits. Not the entity version: every execution changes that (last execution,
     * return code, lock), the form would never be saved for a command that runs often.
     */
    public static function fingerprint(ScheduledCommandInterface $command): string
    {
        return hash('sha256', serialize([
            $command->getCommand(),
            $command->getArguments(),
            $command->getCronExpression(),
            $command->getLogFile(),
            $command->getPriority(),
            $command->isExecuteImmediately(),
            $command->isDisabled(),
            $command->getPingBackUrl(),
            $command->getPingBackFailedUrl(),
            $command->getNotes(),
            $command->getTags(),
            $command->getTimeout(),
            $command->isCatchUp(),
            $command->getRetries(),
            $command->getRetryDelay(),
        ]));
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            /** @var ScheduledCommandInterface $scheduledCommand */
            $scheduledCommand = $event->getData();
            $form = $event->getForm();
            $options = [
                'label' => 'detail.name',
                'required' => true,
            ];

            if (!is_null($scheduledCommand->getId())) {
                // the name identifies the command (CLI, API, notifications): it can't be changed. "disabled", not only
                // the HTML attribute "readonly": the submitted value is ignored, also in a crafted request
                $options['disabled'] = true;
            }

            $form->add('name',
                TextType::class,
                $options);

            if (!is_null($scheduledCommand->getId())) {
                // detects changes by others while the form was open, see DetailController::edit()
                $form->add('fingerprint', HiddenType::class, [
                    'mapped' => false,
                    'data' => self::fingerprint($scheduledCommand),
                ]);
            }
        });

        $builder->add(
            'command',
            CommandChoiceType::class,
            [
                'label' => 'detail.command',
                'required' => true,
            ]
        );

        $builder->add(
            'arguments',
            TextType::class,
            [
                'label' => 'detail.arguments',
                'required' => false,
            ]
        );

        $builder->add(
            'cronExpression',
            TextType::class,
            [
                'label' => 'detail.cronExpression',
                'required' => true,
            ]
        );

        $builder->add(
            'logFile',
            TextType::class,
            [
                'label' => 'detail.logFile',
                'required' => false,
                'help' => 'detail.logFile.help',
            ],
        );

        $builder->add(
            'priority',
            IntegerType::class,
            [
                'label' => 'detail.priority',
                'empty_data' => 0,
                'required' => false,
            ]
        );

        $builder->add(
            'executeImmediately',
            CheckboxType::class,
            [
                'label' => 'detail.executeImmediately',
                'required' => false,
                'help' => 'detail.executeImmediately.help',
            ]
        );

        $builder->add(
            'disabled',
            CheckboxType::class,
            [
                'label' => 'detail.disabled',
                'required' => false,
            ]
        );

        $builder->add(
            'catchUp',
            CheckboxType::class,
            [
                'label' => 'detail.catchUp',
                'required' => false,
                'help' => 'detail.catchUp.help',
            ]
        );

        $builder->add(
            'timeout',
            IntegerType::class,
            [
                'label' => 'detail.timeout',
                'required' => false,
                'help' => 'detail.timeout.help',
                'attr' => ['min' => 1],
            ]
        );

        $builder->add(
            'retries',
            IntegerType::class,
            [
                'label' => 'detail.retries',
                'required' => false,
                'empty_data' => '0',
                'help' => 'detail.retries.help',
                'attr' => ['min' => 0, 'max' => 100],
            ]
        );

        $builder->add(
            'retryDelay',
            IntegerType::class,
            [
                'label' => 'detail.retryDelay',
                'required' => false,
                'empty_data' => '60',
                'help' => 'detail.retryDelay.help',
                'attr' => ['min' => 1],
            ]
        );

        $builder->add(
            'pingBackUrl',
            UrlType::class,
            [
                'label' => 'detail.pingBackUrl',
                'required' => false,
                'default_protocol' => null,
            ]
        );

        $builder->add(
            'pingBackFailedUrl',
            UrlType::class,
            [
                'label' => 'detail.pingBackFailedUrl',
                'required' => false,
                'default_protocol' => null,
            ]
        );

        $builder->add(
            'notes',
            TextareaType::class,
            [
                'label' => 'detail.notes',
                'required' => false,
                'empty_data' => '',
            ]
        );

        $builder->add(
            'tags',
            TextType::class,
            [
                'label' => 'detail.tags',
                'required' => false,
                'empty_data' => '',
                'help' => 'detail.tags.help',
            ]
        );
        // the entity stores a list, the GUI edits a comma separated string ("billing, nightly")
        $builder->get('tags')->addModelTransformer(new CallbackTransformer(
            self::tagsToString(...),
            static fn (?string $tags): array => explode(',', (string) $tags),
        ));

        $builder->add(
            'save',
            SubmitType::class,
            [
                'label' => 'action.save',
            ]
        );
    }

    /**
     * @param list<string>|null $tags
     */
    private static function tagsToString(?array $tags): string
    {
        return implode(', ', $tags ?? []);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(
            [
                'data_class' => $this->scheduledCommandClass,
                'wrapper_attr' => 'default_wrapper',
                'translation_domain' => 'DukecityCommandScheduler',
            ]
        );
    }

    public function getBlockPrefix(): string
    {
        return 'command_scheduler_detail';
    }
}
