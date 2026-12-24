<?php /** @noinspection ALL */

namespace App\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommandInterface;
use Dukecity\CommandSchedulerBundle\Form\Type\CommandChoiceType;
use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ArrayField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Field\UrlField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * EasyAdmin CRUD controller for scheduled commands.
 *
 * The custom actions (execute, unlock, enable/disable) change state: they are sent as POST forms
 * (renderAsForm() + #[AdminRoute] restricted to POST) and every action URL carries a CSRF token that
 * is validated before anything is changed. EasyAdmin has no hidden fields for custom actions, so the token is part
 * of the URL and can end up in access logs: it is only valid for this action and this command (and the session).
 *
 * Requires EasyAdmin 5 (tested with >= 5.10.4); custom actions need the #[AdminRoute] attribute.
 *
 * If you use a custom entity, replace ScheduledCommand::class in getEntityFqcn() and in the @extends tag.
 *
 * @link https://symfony.com/bundles/EasyAdminBundle/current/actions.html
 *
 * @extends AbstractCrudController<ScheduledCommand>
 */
#[IsGranted('ROLE_ADMIN')]
class ScheduledCommandCrudController extends AbstractCrudController
{
    private const CSRF_TOKEN_ID = 'easyadmin_scheduled_command_action';

    public function __construct(
        private readonly CommandParser $commandParser,
        private readonly AdminUrlGenerator $adminUrlGenerator,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return ScheduledCommand::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Scheduled command')
            ->setEntityLabelInPlural('Scheduled commands')
            ->setSearchFields(['name', 'command', 'arguments'])
            ->setDefaultSort(['priority' => 'DESC', 'name' => 'ASC']);
    }

    public function configureActions(Actions $actions): Actions
    {
        $execute = Action::new('executeCommand', 'Execute', 'fa fa-play')
            ->displayIf(static fn (ScheduledCommandInterface $command): bool => !$command->isDisabled())
            ->linkToUrl(fn (ScheduledCommandInterface $command): string => $this->actionUrl('executeCommand', $command))
            ->renderAsForm();

        $unlock = Action::new('unlockCommand', 'Unlock', 'fa fa-unlock')
            ->linkToUrl(fn (ScheduledCommandInterface $command): string => $this->actionUrl('unlockCommand', $command))
            ->displayIf(static fn (ScheduledCommandInterface $command): bool => (bool) $command->isLocked())
            ->renderAsForm();

        $toggle = Action::new('toggleCommand', 'Enable / disable', 'fa fa-power-off')
            ->linkToUrl(fn (ScheduledCommandInterface $command): string => $this->actionUrl('toggleCommand', $command))
            ->renderAsForm();

        return $actions
            ->add(Crud::PAGE_INDEX, $execute)
            ->add(Crud::PAGE_INDEX, $unlock)
            ->add(Crud::PAGE_INDEX, $toggle)
            ->add(Crud::PAGE_DETAIL, $execute)
            ->add(Crud::PAGE_DETAIL, $unlock)
            ->add(Crud::PAGE_DETAIL, $toggle);
    }

    public function configureFields(string $pageName): iterable
    {
        $id = IdField::new('id', 'ID')->hideOnForm();
        // the entity setters of name, command, cronExpression, priority and notes don't accept null:
        // map empty inputs to ''/0 so they reach the validation (NotBlank, ...) instead of failing with a TypeError
        $name = TextField::new('name')->setEmptyData('');

        // EasyAdmin cannot render the namespaced (multidimensional) command list, so flatten it.
        // Only commands from the allowed namespaces (excluded/included_command_namespaces, excluded_commands) are offered.
        $command = ChoiceField::new('command')
            ->setChoices($this->commandParser->reduceNamespacedCommands($this->commandParser->getCommands()))
            ->setFormType(CommandChoiceType::class)
            ->setEmptyData('');

        $arguments = TextField::new('arguments');
        $cronExpression = TextField::new('cronExpression')->setEmptyData('');
        $logFile = TextField::new('logFile')
            ->setHelp('Plain file name ending with ".log", stored in the log directory (e.g. "my-command.log").');
        $priority = IntegerField::new('priority')->setEmptyData('0');
        $timeout = IntegerField::new('timeout')
            ->setHelp('Seconds after which the command counts as timed out (process stopped with "process_isolation", reported by the monitor). Empty: the options "process_timeout" / "lock_timeout".');
        $catchUp = BooleanField::new('catchUp')
            ->setHelp('Run once as soon as possible after missed runs (scheduler down, command still running). Off: skip them.');
        $retries = IntegerField::new('retries')->setEmptyData('0')
            ->setHelp('Run a failed command again (return code not 0, exception, timeout), up to this many times. 0: no retries.');
        $retryDelay = IntegerField::new('retryDelay')->setEmptyData('60')
            ->setHelp('Seconds between a failed run and its retry.');
        $retryAt = DateTimeField::new('retryAt')->setFormat('short', 'short');
        $lastExecution = DateTimeField::new('lastExecution')->setFormat('short', 'short');
        $lastReturnCode = IntegerField::new('lastReturnCode');
        $disabled = BooleanField::new('disabled')->renderAsSwitch(false);
        $locked = BooleanField::new('locked')->renderAsSwitch(false);
        $executeImmediately = BooleanField::new('executeImmediately');
        $pingBackUrl = UrlField::new('pingBackUrl');
        $pingBackFailedUrl = UrlField::new('pingBackFailedUrl');
        $notes = TextareaField::new('notes')->setEmptyData('');
        // one input per tag; the entity trims them and drops empty entries and duplicates
        $tags = ArrayField::new('tags');

        if (Crud::PAGE_INDEX === $pageName) {
            return [
                $id->hideOnIndex(),
                $name,
                $disabled,
                $command,
                $arguments,
                $tags,
                $cronExpression,
                $priority,
                $lastExecution,
                $lastReturnCode,
                $locked,
            ];
        }

        if (Crud::PAGE_DETAIL === $pageName) {
            return [
                $id, $name, $command, $arguments, $tags, $cronExpression, $priority, $timeout, $catchUp, $logFile,
                $retries, $retryDelay, $retryAt, $disabled, $locked, $executeImmediately, $lastExecution, $lastReturnCode,
                $pingBackUrl, $pingBackFailedUrl, $notes,
            ];
        }

        // NEW / EDIT: the entity's validation constraints (cron expression, log file name, URLs) apply here too
        return [
            FormField::addFieldset('Command'),
            $name,
            $command,
            $arguments,
            $cronExpression,
            $priority,
            $timeout,
            $catchUp,
            $retries,
            $retryDelay,
            $logFile,
            $tags,
            $disabled,
            $executeImmediately,
            FormField::addFieldset('Monitoring'),
            $pingBackUrl,
            $pingBackFailedUrl,
            $notes,
        ];
    }

    /** @param AdminContext<ScheduledCommand> $context */
    #[AdminRoute('/{entityId}/execute', name: 'execute', options: ['methods' => ['POST']])]
    public function executeCommand(AdminContext $context): RedirectResponse
    {
        $command = $this->getCommandWithValidToken($context, 'executeCommand');

        // a disabled command is not run: the flag would stay and run it as soon as somebody enables it
        if ($command->isDisabled()) {
            $this->addFlash('danger', sprintf('Command "%s" is disabled, it was not executed.', $command->getName()));

            return $this->redirectToIndex();
        }

        $command->setExecuteImmediately(true);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Command "%s" will be executed during the next scheduler run.', $command->getName()));

        return $this->redirectToIndex();
    }

    /** @param AdminContext<ScheduledCommand> $context */
    #[AdminRoute('/{entityId}/unlock', name: 'unlock', options: ['methods' => ['POST']])]
    public function unlockCommand(AdminContext $context): RedirectResponse
    {
        $command = $this->getCommandWithValidToken($context, 'unlockCommand');
        $command->setLocked(false);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Command "%s" unlocked.', $command->getName()));

        return $this->redirectToIndex();
    }

    /** @param AdminContext<ScheduledCommand> $context */
    #[AdminRoute('/{entityId}/toggle', name: 'toggle', options: ['methods' => ['POST']])]
    public function toggleCommand(AdminContext $context): RedirectResponse
    {
        $command = $this->getCommandWithValidToken($context, 'toggleCommand');
        $command->setDisabled(!$command->isDisabled());
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Command "%s" %s.', $command->getName(), $command->isDisabled() ? 'disabled' : 'enabled'));

        return $this->redirectToIndex();
    }

    /**
     * URL of a custom CRUD action, including a CSRF token.
     */
    private function actionUrl(string $action, ScheduledCommandInterface $command): string
    {
        return $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction($action)
            ->setEntityId($command->getId())
            ->set('_token', $this->csrfTokenManager->getToken(self::csrfTokenId($action, $command))->getValue())
            ->generateUrl();
    }

    /**
     * @param AdminContext<ScheduledCommand> $context
     */
    private function getCommandWithValidToken(AdminContext $context, string $action): ScheduledCommandInterface
    {
        $request = $context->getRequest();
        $token = (string) ($request->request->get('_token') ?? $request->query->get('_token'));

        $command = $context->getEntity()->getInstance();

        if (!$command instanceof ScheduledCommandInterface) {
            throw new NotFoundHttpException('Scheduled command not found.');
        }

        if (!$this->isCsrfTokenValid(self::csrfTokenId($action, $command), $token)) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        return $command;
    }

    /**
     * One token per action and command: a token from a logged URL is useless for any other action.
     */
    private static function csrfTokenId(string $action, ScheduledCommandInterface $command): string
    {
        return self::CSRF_TOKEN_ID.'.'.$action.'.'.$command->getId();
    }

    private function redirectToIndex(): RedirectResponse
    {
        return $this->redirect(
            $this->adminUrlGenerator->setController(self::class)->setAction(Action::INDEX)->unset('_token')->unset('entityId')->generateUrl()
        );
    }
}
