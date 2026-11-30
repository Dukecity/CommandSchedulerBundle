CommandSchedulerBundle
======================

[![Code_Checks](https://github.com/Dukecity/CommandSchedulerBundle/actions/workflows/code_checks.yaml/badge.svg?branch=main)](https://github.com/Dukecity/CommandSchedulerBundle/actions/workflows/code_checks.yaml)
[![codecov](https://codecov.io/gh/Dukecity/CommandSchedulerBundle/branch/main/graph/badge.svg?token=V3IZ35QH9D)](https://codecov.io/gh/Dukecity/CommandSchedulerBundle)
![CodeRabbit Pull Request Reviews](https://img.shields.io/coderabbit/prs/github/Dukecity/CommandSchedulerBundle?utm_source=oss&utm_medium=github&utm_campaign=Dukecity%2FCommandSchedulerBundle&labelColor=171717&color=FF570A&link=https%3A%2F%2Fcoderabbit.ai&label=CodeRabbit+Reviews)

This bundle will allow you to easily manage scheduling for Symfony's console commands (native or not) with cron expression.
See [Wiki](https://github.com/Dukecity/CommandSchedulerBundle/wiki) for Details

## Versions & Dependencies

Please read [Upgrade-News for Version 7](UPGRADE.md)

Version 7.x has the goal to use modern Php and Symfony features and low maintenance.
So only PHP >= 8.5 and Symfony ^8.2 are supported at the moment.

The following table shows the compatibilities of different versions of the bundle :

| Version                                                                    | Symfony        | PHP   |
|----------------------------------------------------------------------------|----------------|-------|
| [7.x (main)](https://github.com/Dukecity/CommandSchedulerBundle/tree/main) | ^8.2    | >=8.5 |
| [6.x](https://github.com/Dukecity/CommandSchedulerBundle/tree/6.x) | ^7.0 + ^8.0    | >=8.2 |
| [5.x](https://github.com/Dukecity/CommandSchedulerBundle/tree/5.x)         | ^5.4 + ^6.0    | >=8.0 |
| [4.x](https://github.com/Dukecity/CommandSchedulerBundle/tree/4.x)         | ^4.4.20 + ^5.3 | >=8.0 |
| [3.x](https://github.com/Dukecity/CommandSchedulerBundle/tree/3.x)         | ^4.4.20 + ^5.3 | >=7.3 |
| [2.2.x](https://github.com/Dukecity/CommandSchedulerBundle/tree/2.2)       | ^3.4 + ^4.3    | ^7.1  |


## Install

When using Symfony Flex there is an [installation recipe](https://github.com/symfony/recipes-contrib/tree/main/dukecity/command-scheduler-bundle/3.0).  
To use it, you have to enable contrib recipes on your project : 

```sh
composer config extra.symfony.allow-contrib true
composer req dukecity/command-scheduler-bundle
```

#### Update Database

If you're using DoctrineMigrationsBundle (recommended way):

```sh
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

Without DoctrineMigrationsBundle:

```sh
php bin/console doctrine:schema:update --force
```

#### Install Assets

```sh
php bin/console assets:install --symlink --relative public
```

#### Secure your route
Add this line to your security config.

    - { path: ^/command-scheduler, role: ROLE_ADMIN } 

The list actions (toggle, remove, execute, unlock) are protected against CSRF and need
`symfony/security-csrf` with `framework.csrf_protection: true`.

Check new URL /command-scheduler/list

#### Restrict the available commands
Hide whole namespaces or single commands from the command select of the UI and from the API.
`scheduler:execute` refuses to run them as well, wherever the scheduled command was created.
`excluded_command_namespaces` and `included_command_namespaces` cannot be combined; `excluded_commands`
works together with both.

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    excluded_command_namespaces: [ 'debug' ]           # or: included_command_namespaces: [ 'app', 'cache' ]
    excluded_commands: [ 'cache:clear', 'doctrine:schema:drop' ]
```

Commands that give access to the database, secrets or the file system, destroy data or disrupt the application
are always excluded, independent of these options:
`doctrine:query:sql` / `dbal:run-sql`, `doctrine:query:dql`, `doctrine:database:drop`,
`doctrine:schema:drop`, `doctrine:schema:update`, `doctrine:fixtures:load`, `doctrine:migrations:migrate`,
`doctrine:migrations:execute`, `doctrine:migrations:rollup`, `doctrine:migrations:version`, `translation:push`,
`error:dump` (`--force` deletes any directory), `session:clear`, `scheduler:start`, `scheduler:stop`
and the namespaces `secrets` and `make`
(`CommandParser::DANGEROUS_COMMANDS` / `DANGEROUS_NAMESPACES`). Anyone with access to the GUI could otherwise
run arbitrary SQL or delete files. Only if every GUI user may do that:

```yaml
dukecity_command_scheduler:
    allow_dangerous_commands: true
```

The deny list can't know the commands of your application and other bundles. The safest setup is an allow list
of the namespaces you actually schedule, e.g. `included_command_namespaces: [ 'app', 'cache' ]`.

The GUI pages send `X-Frame-Options: SAMEORIGIN` and `Content-Security-Policy: frame-ancestors 'self'`
(clickjacking), unless your application already sets these headers.

#### Monitoring
`php bin/console scheduler:monitor` sends a notification (via the [Symfony Notifier](https://symfony.com/doc/current/notifier.html))
to `monitor_mail` if commands failed or are locked longer than `lock_timeout`. Use `--dump` to print the result instead.

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    monitor_mail: [ 'admin@example.com' ]
    monitor_mail_subject: 'cronjob monitoring %%s, %%s'  # 1st %%s = hostname, 2nd %%s = date
    send_ok: false                                     # true: also notify if no command failed
```

For external uptime checks, `GET /command-scheduler/monitor` returns HTTP 200 if all commands are fine and
HTTP 417 with `{"FAILED": <count>}` otherwise. Set `monitor_endpoint_details: true` to list the failed commands
(name, command, tags, state). Only exempt this route from the `^/command-scheduler` access rule if you need to.

## Features and Changelog

Please read [Changelog](CHANGELOG.md)

## Screenshots
![list](Resources/doc/images/scheduled-list.png)

![new](Resources/doc/images/new-schedule.png)

![new2](Resources/doc/images/command-list.png)

## Extending the ScheduledCommand Entity

You can extend the default `ScheduledCommand` entity to add custom fields or behavior. The bundle uses a MappedSuperclass pattern with an interface for maximum flexibility.

### Creating a Custom Entity

1. Create your custom entity extending `BaseScheduledCommand`:

```php
<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Dukecity\CommandSchedulerBundle\Entity\BaseScheduledCommand;

#[ORM\Entity]
#[ORM\Table(name: 'scheduled_command')]
class MyScheduledCommand extends BaseScheduledCommand
{
    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $customField = null;

    public function getCustomField(): ?string
    {
        return $this->customField;
    }

    public function setCustomField(?string $customField): static
    {
        $this->customField = $customField;
        return $this;
    }
}
```

2. Configure the bundle to use your custom entity:

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    scheduled_command_class: App\Entity\MyScheduledCommand
```

3. Update your database schema:

```sh
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

### Available Extension Points

- `ScheduledCommandInterface` - Contract for all scheduled command entities
- `BaseScheduledCommand` - MappedSuperclass with all base properties and methods
- `ScheduledCommand` - Default concrete entity (used if no custom class configured)
- `ScheduledCommandFactory` - Service for creating entity instances

## Documentation

See the [documentation here](https://github.com/Dukecity/CommandSchedulerBundle/wiki).

## License

This bundle is under the MIT license. See the [complete license](Resources/meta/LICENCE) for info.
