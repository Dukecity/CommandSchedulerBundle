<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Controller;

use Dukecity\CommandSchedulerBundle\Controller\DetailController;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandFactory;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandManager;
use Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\OptionsResolver\Exception\UndefinedOptionsException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Without the CSRF form extension the detail form must fail instead of accepting unprotected submissions.
 */
class DetailControllerCsrfTest extends TestCase
{
    public function testMissingCsrfExtensionFailsClosed(): void
    {
        // what the form factory throws if the "csrf_protection" option is unknown (no CSRF form extension)
        $formFactory = $this->createStub(FormFactoryInterface::class);
        $formFactory->method('create')
            ->willThrowException(new UndefinedOptionsException('The options "csrf_protection", "csrf_token_id" do not exist.'));

        $container = new Container();
        $container->set('form.factory', $formFactory);

        $controller = new DetailController(
            $this->createStub(ScheduledCommandStore::class),
            new ScheduledCommandFactory(ScheduledCommand::class),
            $this->createStub(ScheduledCommandManager::class),
            $this->createStub(TranslatorInterface::class),
        );
        $controller->setContainer($container);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires CSRF protection');

        $controller->edit(new Request());
    }
}
