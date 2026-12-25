CommandSchedulerBundle
======================

[![Code_Checks](https://github.com/Dukecity/CommandSchedulerBundle/actions/workflows/code_checks.yaml/badge.svg?branch=main)](https://github.com/Dukecity/CommandSchedulerBundle/actions/workflows/code_checks.yaml)
[![codecov](https://codecov.io/gh/Dukecity/CommandSchedulerBundle/branch/main/graph/badge.svg?token=V3IZ35QH9D)](https://codecov.io/gh/Dukecity/CommandSchedulerBundle)
![CodeRabbit Pull Request Reviews](https://img.shields.io/coderabbit/prs/github/Dukecity/CommandSchedulerBundle?utm_source=oss&utm_medium=github&utm_campaign=Dukecity%2FCommandSchedulerBundle&labelColor=171717&color=FF570A&link=https%3A%2F%2Fcoderabbit.ai&label=CodeRabbit+Reviews)

This bundle will allow you to easily manage scheduling for Symfony's console commands (native or not) with cron expression.
See [Wiki](https://github.com/Dukecity/CommandSchedulerBundle/wiki) for Details

## Versions & Dependencies

Upgrading from 6.x? Start with the [upgrade checklist](UPGRADE.md#checklist); the [changelog](CHANGELOG.md) lists
everything new in 7.0.

Version 7.x uses modern PHP and Symfony features and aims at low maintenance: it requires PHP >= 8.5 and Symfony ^8.2.

The following table shows the compatibilities of different versions of the bundle :

| Version                                                                    | Symfony        | PHP   |
|----------------------------------------------------------------------------|----------------|-------|
| [7.x (main)](https://github.com/Dukecity/CommandSchedulerBundle/tree/main) | ^8.2           | >=8.5 |
| [6.x](https://github.com/Dukecity/CommandSchedulerBundle/tree/6.x)         | ^7.4 + ^8.0    | >=8.2 |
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

If you're using DoctrineMigrationsBundle (recommended way), let the bundle register its own migrations:

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    register_migrations: true
```

```sh
php bin/console doctrine:migrations:migrate
```

They create the tables of the bundle, or add the columns and indexes an existing table (of an older version) lacks;
existing columns are never changed or dropped. The migration of the `execution_history` table is only registered
while that option is enabled. They assume the `underscore` naming strategy (the Symfony default), the bundle's
`ScheduledCommand` entity and the connection of your migrations: with a custom entity class, another naming strategy
or a `doctrine_manager` on another connection, generate your own migrations instead:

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

The GUI uses Bootstrap, Bootstrap Icons and DataTables (no jQuery), shipped in `Resources/public`. Their versions,
licenses and sources are listed in `Resources/vendor-assets.json`. To update one (in a clone of the repository), change
its `version`, remove the `sha256` of its files and run `php bin/update-vendor-assets.php`; a download that doesn't match
an existing `sha256` is refused. `--check` compares the files with the manifest.

The GUI has no inline scripts, event handlers or style attributes and loads everything from your host. Its pages send
this strict Content-Security-Policy (Bootstrap uses `data:` images for form controls), unless your application already
sets one:

```
default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'self'
```

If your assets come from another host (CDN) or your template overrides use inline scripts, change it:

```yaml
dukecity_command_scheduler:
    content_security_policy: "default-src 'self' https://cdn.example.com; frame-ancestors 'self'"   # null: only frame-ancestors 'self'
```

#### Secure your route
Everybody who reaches `/command-scheduler` can schedule and run console commands. The bundle therefore requires the
role `ROLE_ADMIN` on every page and API endpoint except the monitor endpoint (`/command-scheduler/api/v2/monitor`).
This needs `symfony/security-bundle` and a firewall covering `/command-scheduler`; without the security bundle the
pages fail with an exception instead of being served unprotected. Use another role with:

```yaml
dukecity_command_scheduler:
    access_role: ROLE_OPS       # default: ROLE_ADMIN
```

`access_role: null` turns the check off. Only do that if your application protects the routes in another way
(`access_control`, an upstream proxy, ...): otherwise the GUI is open to everybody.

We recommend an `access_control` rule in your security config as well, it also covers the monitor endpoint:

    - { path: ^/command-scheduler, role: ROLE_ADMIN }

If external uptime checks need the monitor endpoint, exempt exactly this route and put the rule **before** the
admin rule (the first matching rule wins). Never exempt a broader prefix: `/command-scheduler/api/v2/commands` returns
the arguments of all commands.

    - { path: ^/command-scheduler/api/v2/monitor$, roles: PUBLIC_ACCESS }
    - { path: ^/command-scheduler, role: ROLE_ADMIN }

The list actions (toggle, remove, execute, unlock) are protected against CSRF and need
`symfony/security-csrf` with `framework.csrf_protection: true`.

Check new URL /command-scheduler/list

#### Restrict the available commands
Hide whole namespaces or single commands from the command select of the UI and from the API.
`scheduler:execute` refuses to run them as well, wherever the scheduled command was created.
`excluded_command_namespaces` and `included_command_namespaces` cannot be combined; `excluded_commands`
works together with both. `included_commands` is an allow list of single commands; together with
`included_command_namespaces` a command is allowed if it is listed in either of them. Exclusions always win.

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    excluded_command_namespaces: [ 'debug' ]           # or: included_command_namespaces: [ 'app', 'cache' ]
    excluded_commands: [ 'cache:clear', 'doctrine:schema:drop' ]
```

The strictest setup: allow only the commands you actually schedule.

```yaml
dukecity_command_scheduler:
    included_command_namespaces: [ 'app' ]                   # optional: all commands of your application
    included_commands: [ 'cache:pool:prune', 'doctrine:schema:validate' ]
```

Commands that give access to the database, secrets or the file system, destroy data or disrupt the application
are always excluded, independent of these options:
`doctrine:query:sql` / `dbal:run-sql`, `doctrine:query:dql`, `doctrine:database:drop`,
`doctrine:schema:drop`, `doctrine:schema:update`, `doctrine:fixtures:load`, `doctrine:migrations:migrate`,
`doctrine:migrations:execute`, `doctrine:migrations:rollup`, `doctrine:migrations:version`, `translation:push`,
`translation:pull`, `translation:extract`, `error:dump` (`--force` deletes any directory), `assets:install` (writes
into any directory), `session:clear`, `messenger:failed:remove`, commands that print secrets (`debug:container`,
`debug:config`, `debug:dotenv`), `mailer:test` (sends any mail),
commands that change the configuration or code of the application (`dotenv:dump`, `importmap:require` /
`remove` / `update`, `doctrine:migrations:diff` / `generate` / `dump-schema`), `server:dump` / `server:log` (never return),
the scheduler commands that start / stop the daemon or manage other scheduled commands (`scheduler:start`,
`scheduler:stop`, `scheduler:add`, `scheduler:remove`, `scheduler:delete`, `scheduler:disable`, `scheduler:enable`, `scheduler:unlock`,
`scheduler:execute`, `scheduler:execute-immediately`, `scheduler:sync`) and the namespaces `secrets` and `make`
(`CommandPolicy::DANGEROUS_COMMANDS` / `DANGEROUS_NAMESPACES`). They can't be allowed via `included_commands`. Anyone with access to the GUI could otherwise
run arbitrary SQL or delete files. If you need some of them, allow exactly those:

```yaml
dukecity_command_scheduler:
    allowed_dangerous_commands: [ 'assets:install' ]
```

GUI users can run them with any arguments. The names must be exact (no namespaces), exclusions still win, and with
`included_commands` / `included_command_namespaces` the command has to be listed there as well.
`allow_dangerous_commands: true` allows all of them: only if every GUI user may run arbitrary SQL, read secrets and
delete files.

The deny list can't know the commands of your application and other bundles (e.g. `messenger:consume` without
`--time-limit` blocks the scheduler as well). The safest setup is an allow list of the commands you actually
schedule (`included_commands`, `included_command_namespaces`).

The GUI pages send `X-Frame-Options: SAMEORIGIN` (clickjacking) and a strict `Content-Security-Policy` (see above, option
`content_security_policy`), unless your application already sets these headers.

Credentials in the messages of exceptions (passwords in DSNs, `token=...`, authorization headers) are masked in the log
files, the execution history, the API and the failure notifications. This is a best effort for the usual formats, and the
output of the commands themselves is stored as it is: don't print secrets. New log files and directories are not
accessible for other users of the host.

#### Monitoring
`php bin/console scheduler:monitor` sends a notification (via the [Symfony Notifier](https://symfony.com/doc/current/notifier.html))
to `monitor_mail` if commands failed, are locked longer than `lock_timeout` (one day without it) or have an invalid schedule (they would
never run); the notification gives the reason for each command. Use `--dump` to print the result instead.

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    monitor_mail: [ 'admin@example.com' ]
    monitor_mail_subject: 'cronjob monitoring %%s, %%s'  # 1st %%s = hostname, 2nd %%s = date
    send_ok: false                                     # true: also notify if no command failed
```

In the subject only the two `%s` placeholders are replaced (written `%%s` in YAML: `%%` is an escaped `%` in container parameters).

`scheduler:monitor` runs on its own schedule. To hear about a failure right away, enable `failure_notification`: the
scheduler sends a notification right after the failed run (also through the Symfony Notifier, so e-mail, Slack,
Teams, ... work):

```yaml
dukecity_command_scheduler:
    failure_notification:
        enabled: true
        recipients: [ 'ops@example.com' ]        # default: monitor_mail
        channels: [ 'email', 'chat/slack' ]      # default: [email]; []: the notifier's channel policy (importance "high")
        subject: 'Scheduled command "{name}" failed on {host}'   # also {command}, {status}
```

It contains the command, status, return code, error message, duration, host and, with
`execution_history.output_length`, the end of the output. It is sent for every failed run (also "not allowed" and
"command not found"), except a run that will be retried: only the last retry is reported. A notification that can't be
sent is logged and doesn't affect the scheduler. Commands that fail every minute send a notification every minute:
use retries or `scheduler:monitor` for those.

For external uptime checks, `GET /command-scheduler/api/v2/monitor` returns HTTP 200 if all commands are fine and
HTTP 503 otherwise, with `{"status": "ok"|"failed", "failed": <count>, "checked_at": "<ISO 8601>"}`. Set
`monitor_endpoint_details: true` to also list the failed commands (`commands`: id, name, command, tags, reason
`failed` or `lock_timeout`, last return code and execution). Only exempt this route from the `^/command-scheduler`
access rule if you need to, and only this route (see [Secure your route](#secure-your-route)).

#### JSON API

Read only, `GET` under `/command-scheduler/api/v2` (protected by `access_role` and your `^/command-scheduler` access rule):

| Endpoint | Returns |
|---|---|
| `/commands[?tag=billing]` | all scheduled commands |
| `/commands/{id}` | one scheduled command |
| `/commands/{id}/executions[?limit=20]` | its latest executions, newest first (`execution_history`, limit 1–500) |
| `/monitor` | the health check above |
| `/console-commands` | the allowed console commands by namespace |
| `/console-commands/details[?names=about,cache:clear]` | their arguments and options |
| `/cron-expressions/translate?expression=0 * * * *[&lang=de]` | a description of a cron expression (`lang=pt_BR` falls back to `pt`, see `lang` in the response) |

Resources are wrapped in `data`, fields are snake_case, dates ISO 8601. Errors are
[RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problem details (`application/problem+json`) with status 400, 404
or 422. Ping back URLs are never returned.

#### Scheduled commands defined in code

Instead of creating scheduled commands in the GUI on every environment, define them next to the console command
(the command service must be autoconfigured, the default):

```php
use Dukecity\CommandSchedulerBundle\Attribute\AsScheduledCommand;

#[AsCommand(name: 'app:report')]
#[AsScheduledCommand(cron: '0 6 * * *', arguments: '--period=daily', tags: ['reports'])]
#[AsScheduledCommand(cron: '0 7 * * 1', name: 'weekly-report', arguments: '--period=weekly', timeout: 3600)]
class ReportCommand extends Command
```

or in the configuration (for commands of other packages), keyed by the name of the scheduled command:

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    scheduled_commands:
        cache-warmup:
            command: cache:warmup
            cron: '*/30 * * * *'
            # arguments: '', priority: 0, log_file: ~, tags: [], timeout: ~, catch_up: true, enabled: true
```

Run `scheduler:sync` on every deployment (after the migrations). It creates the missing commands and writes changed
definitions into the stored ones:

```bash
php bin/console scheduler:sync            # --dry-run: only show the changes
```

- The definition (command, arguments, cron expression, priority, log file, tags, timeout, catch-up) is owned by the
  code: changes made in the GUI are overwritten by the next sync (the form says so).
- The state is not: an operator can disable a command, `enabled` only sets the state of a new command. Ping back URLs
  and notes can be edited in the GUI as well.
- A command whose definition is removed is disabled (`--prune`: deleted, with its execution history).
- Commands created in the GUI or with `scheduler:add` are not touched, except one with the name of a definition: the
  code takes it over.
- The exit code is 1 if a definition is invalid (validated like the GUI); the other definitions are synced.

#### Running the scheduler

Something has to run the due commands every minute. Pick one of three runners; they all execute the commands the
same way (locking, retries, execution history, events, ping back) and read them from the database on every run, so
changes made in the GUI apply right away. Run only one of them per database.

| Runner | Use it when | You need |
|---|---|---|
| Cron job: `* * * * * php bin/console scheduler:execute` | you have cron (the simplest setup, nothing runs between the minutes) | crontab access |
| `scheduler:start --blocking` ([daemon](#scheduler-daemon)) | there is no cron, e.g. in a container, but a process manager | systemd, supervisor, a container restart policy |
| `symfony_scheduler` ([Symfony Scheduler](#symfony-scheduler)) | the app already runs Messenger workers | `symfony/scheduler`, `symfony/messenger`, a worker |

Add `process_isolation` to the two long-running runners: otherwise a fatal error of a scheduled command stops them.

#### Scheduler daemon

Instead of a cron job running `scheduler:execute` every minute, `scheduler:start --blocking` runs it at the start of
every minute. SIGTERM and SIGINT stop it after the current run, never during one. Run it under a process manager
that restarts it, with limits so memory and state don't build up:

```bash
php bin/console scheduler:start --blocking --time-limit=3600 --memory-limit=128M
```

A systemd unit, for example:

```ini
[Service]
ExecStart=/usr/bin/php /var/www/app/bin/console scheduler:start --blocking --time-limit=3600 --memory-limit=128M --env=prod
Restart=always
User=www-data
```

Without `--blocking` the scheduler forks into the background (requires `pcntl`) and `scheduler:stop` stops it. This
mode, `scheduler:stop` and the option `pid_file` are **deprecated** and will be removed in 8.0: nothing restarts the
background process when it dies, and its errors go nowhere. Use `--blocking` under a process manager instead.

`--max-runs=N` stops after N runs. The database connection is closed between runs, so an idle connection can't be
dropped by the database server. Combine it with `process_isolation` (below): otherwise a fatal error of a scheduled
command stops the daemon.

The background mode keeps its PID file in `%kernel.project_dir%/var/command-scheduler.pid` (option `pid_file`; keep it
out of shared directories like `/tmp`).

#### Symfony Scheduler

Apps that already run Messenger workers can let the [Symfony Scheduler](https://symfony.com/doc/current/scheduler.html)
run the scheduled commands instead of a cron job or `scheduler:start`
(`composer require symfony/scheduler symfony/messenger`):

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    symfony_scheduler: true        # or { name: command_scheduler }
```

```bash
php bin/console messenger:consume scheduler_command_scheduler --time-limit=3600
```

The schedule sends one message every minute; its handler runs the due commands like `scheduler:execute` (same
locking, execution history, events and ping back). The commands are read from the database on every run, so changes
made in the GUI apply without restarting the worker. With several workers, make the schedule stateful and locked, so
the message is generated once a minute and not once per worker:

```yaml
# config/packages/scheduler.yaml
scheduler:
    use_messenger_routing: true    # Symfony 8.2 deprecates leaving it unset
    schedules:
        command_scheduler:
            stateful: true
            lock_factory: lock.factory
```

A failed command does not fail the message (it would be retried): it is logged and reported by `scheduler:monitor`.

#### Process isolation

By default the scheduled commands run inside the `scheduler:execute` process. With `process_isolation` every command
runs in its own PHP process (requires `symfony/process`): a fatal error, an `exit()` or a memory leak of a command
does not stop the scheduler, the command is recorded as failed, its lock is released and the next command runs.

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    process_isolation: true
    console_path: '%kernel.project_dir%/bin/console'  # default
    process_timeout: 3600                             # seconds, default null: no timeout
```

The command, its arguments and the allowed commands are still checked by the scheduler before a process is started.

#### Timeout and missed runs per command

Every scheduled command has two more settings (GUI, `scheduler:add --timeout=SECONDS --no-catch-up`):

- **Timeout** (seconds): with `process_isolation` the process is stopped after this time (the run fails with return
  code -1), instead of after `process_timeout`. The monitor reports the command if it is still locked after this time,
  instead of after `lock_timeout`. Without `process_isolation` a running command can't be stopped: the timeout is then
  only used by the monitor.
- **Catch up missed runs** (default on): a run missed because the scheduler was not running or the command was still
  running is made up once, as soon as possible. Off: missed runs are skipped and the command runs at its next cron
  match. It then runs only during the minute of a cron match: if `scheduler:execute` reaches it later (because the
  commands before it ran long), it is skipped too.

A command never runs twice in parallel, whatever the settings: it is locked while it runs.

#### Retries

A command that fails now and then (a remote API is down, a deadlock) can be retried (GUI, `scheduler:add --retries=3
--retry-delay=300`, `#[AsScheduledCommand(retries: 3, retryDelay: 300)]`):

- **Retries** (default 0): after a failed run (return code not 0, an exception, invalid arguments or a timeout) the
  command runs again, up to this many times. A command that is not allowed or not found is not retried.
- **Retry delay** (seconds, default 60): the time between a failed run and its retry.

The retry is run by the scheduler like any due command (`scheduler:execute`, `scheduler:start` or
`symfony_scheduler`): nothing waits in the meantime, and the next run date in the GUI, `scheduler:list` and the API
shows it. A retry counts as a run: the cron schedule continues from it. A run that succeeds, or the last retry, resets
the counter, so the next failure gets all retries again. A disabled command is not retried. Every attempt is a run of
its own: in the execution history, for the monitor and the ping backs (each failed attempt calls
`ping_back_failed_url`).

#### Ping backs

Each scheduled command can have a ping back URL (called with POST after a successful run) and a ping back failed URL
(after a failed run), e.g. for a heartbeat service like healthchecks.io. Requests to private networks are blocked
unless `ping_back_allow_private_network` is enabled; the URLs are never logged in full.

`ping_back: false` / `ping_back_failed: false` turn the pings after successful / failed runs off for all commands.

By default the request is sent by the scheduler right after the run, before the next command (10 seconds at most).
With `ping_back_async` it is dispatched as a Messenger message instead, so a slow endpoint never delays the
scheduler, and a failed request is retried by the retry strategy of the transport:

```yaml
dukecity_command_scheduler:
    ping_back_async: true          # requires symfony/messenger
framework:
    messenger:
        transports:
            async: '%env(MESSENGER_TRANSPORT_DSN)%'
        routing:
            Dukecity\CommandSchedulerBundle\PingBack\PingBackMessage: async
```

Run a worker (`php bin/console messenger:consume async`). An unrouted message is handled right away, like without the
option. The message holds the URL (with its token) until it is handled: use a transport you trust.

#### Execution history

`lastReturnCode` only tells how the last run ended. With `execution_history` every run is stored in the table
`scheduled_command_execution`: start, end, status (`succeeded`, `failed`, `not_allowed`, `command_not_found`,
`error`), return code, error message, host and the end of the output (also for commands without a log file). The
list shows a history link per command (`/command-scheduler/history/{id}`, the output folds out); on the console:

```bash
php bin/console scheduler:history                  # latest executions of all commands
php bin/console scheduler:history my-job --limit=50
php bin/console scheduler:history my-job --output  # with the end of the output of each execution
```

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    execution_history:
        enabled: true
        keep: 100            # executions kept per command, default 100
        output_length: 4000  # characters of the end of the output kept per execution, 0: none
```

The output is plain text (without colors), an exception adds its message (its trace goes to the log file only). It
is shown to everybody who can open the GUI or the API v2 (`/executions`): set `output_length: 0` if your commands
print secrets.

Create the table before enabling it (`doctrine:migrations:migrate` with `register_migrations`, see above, or your own migration). The bundle maps the
entity only while the option is enabled, also with a custom `scheduled_command_class`. Removing a scheduled command
removes its history; a failure to store an execution is logged and doesn't affect the scheduler.

#### Audit log

Every change of a scheduled command is logged: created, updated, enabled, disabled, unlocked, removed and "execution
requested", with the user (and the impersonator with `switch_user`) and the source `web` or `console`. It covers the GUI,
the console commands, EasyAdmin and your own code, as long as they use Doctrine entities (no SQL or DQL updates). For
updates only the names of the changed fields are logged, as arguments and ping back URLs can contain secrets. What the
scheduler writes with every run is not logged.

The entries have the level `notice` and the channel `command_scheduler_audit`. The usual production configuration of
`symfony/monolog-bundle` (`fingers_crossed`) drops them unless an error follows, so give the channel its own handler:

```yaml
# config/packages/monolog.yaml
when@prod:
    monolog:
        handlers:
            command_scheduler_audit:
                type: rotating_file
                path: '%kernel.logs_dir%/command_scheduler_audit.log'
                level: notice
                channels: [ command_scheduler_audit ]
                max_files: 365
```

Console commands have no user: whoever has shell access is not identified.

#### Configuration reference

All options with their defaults and descriptions:

```bash
php bin/console config:dump-reference dukecity_command_scheduler
```

The output of the scheduled commands is written to the log file chosen per command, in `log_path` (default
`%kernel.logs_dir%/command-scheduler`, `false`: no log files). Keep it apart from the application logs: the file name
is chosen in the GUI.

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

## Development

```bash
vendor/bin/phpunit --no-coverage      # SQLite
composer phpstan && composer cscheck
composer depcheck                     # composer.json lists exactly the packages the code uses
composer mutation                     # mutation testing of Service/ and Schedule/ (Infection, a few minutes)
```

CI also runs the tests against MySQL and PostgreSQL. To do that locally, point `TEST_DATABASE_URL` at an empty
database (the migration tests create and use `<dbname>_migrations` next to it):

```bash
TEST_DATABASE_URL='mysql://root:root@127.0.0.1:3306/scheduler_test?serverVersion=8.4.0' vendor/bin/phpunit --no-coverage
TEST_DATABASE_URL='postgresql://postgres:postgres@127.0.0.1:5432/scheduler_test?serverVersion=17' vendor/bin/phpunit --no-coverage
```

## Documentation

See the [documentation here](https://github.com/Dukecity/CommandSchedulerBundle/wiki).

## License

This bundle is under the MIT license. See the [complete license](Resources/meta/LICENCE) for info.
