<?php

namespace App\Tests\App\EasyAdmin;

use App\Controller\Admin\ScheduledCommandCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\HttpFoundation\Response;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{
    public function index(): Response
    {
        return new Response('dashboard');
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()->setTitle('Test');
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkTo(ScheduledCommandCrudController::class, 'Scheduled commands', 'fa fa-clock');
    }
}
