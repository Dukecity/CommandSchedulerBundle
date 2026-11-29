# EasyAdmin integration

If you want to manage your scheduled commands via [EasyAdmin](https://github.com/EasyCorp/EasyAdminBundle),
use the CRUD controller template [ScheduledCommandCrudController.php](ScheduledCommandCrudController.php)
and adapt it to your needs.

The template requires **EasyAdmin 4.29** (tested with 4.29.18 and newer) and is tested with pretty URLs, the default of
new EasyAdmin applications. With the legacy query string URLs the `#[AdminRoute]` attributes (and so the POST-only
restriction) don't apply, but the CSRF check still does.
It is covered by the bundle's test suite (`Tests/Integration/EasyAdminIntegrationTest.php`).

## Installation

1. Copy `ScheduledCommandCrudController.php` to `src/Controller/Admin/` of your application.
2. If you use a [custom entity](../../../../README.md), return your class from `getEntityFqcn()`.
3. Link it in your dashboard controller:

```php
use App\Controller\Admin\ScheduledCommandCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;

public function configureMenuItems(): iterable
{
    // ...
    yield MenuItem::linkTo(ScheduledCommandCrudController::class, 'Scheduled commands', 'fa fa-clock');
}
```

## Actions

Besides the default CRUD actions (new, edit, delete, detail) the template adds:

| Action             | Effect                                                         | Shown            |
|--------------------|----------------------------------------------------------------|------------------|
| `executeCommand`   | Marks the command to run on the next `scheduler:execute` run   | always           |
| `unlockCommand`    | Removes the lock of a command (e.g. after a crash)             | only if locked   |
| `toggleCommand`    | Enables / disables the command                                 | always           |

## Security

- The controller is restricted with `#[IsGranted('ROLE_ADMIN')]`. Adjust the role to your needs.
- **POST only:** the custom actions are rendered as forms (`renderAsForm()`) and their routes
  (`#[AdminRoute(..., options: ['methods' => ['POST']])]`) only accept POST (pretty URLs).
- **CSRF:** the custom actions change state. Each action URL carries a CSRF token
  (`easyadmin_scheduled_command_action`), validated before anything changes. This requires
  `symfony/security-csrf` and `framework.csrf_protection: true`, the same as the bundle's own UI.
  Don't replace these actions with plain `linkToRoute()` links to the bundle routes
  (`dukecity_command_scheduler_action_*`). Those routes are POST-only and expect the bundle's own CSRF token.
- Forms created through EasyAdmin use the entity's validation constraints: cron expression, log file name
  (a plain `*.log` file name) and ping back URLs.
- Only commands of the allowed namespaces (`excluded_command_namespaces` / `included_command_namespaces` / `excluded_commands`) are
  offered in the command choice.
- Keep protecting the bundle's own routes (`^/command-scheduler`) in `access_control`, even if you only use
  EasyAdmin. They are still registered.

## Upgrading from older templates

Older versions of this guide had an EasyAdmin 2 YAML configuration with
`jmose_command_scheduler_action_execute` / `..._unlock` route actions. These routes no longer exist, and the
bundle's action routes are now POST-only with CSRF protection, so plain links to them stop working.
Use the CRUD controller template above instead.
