# Upgrade to 7.0

Version 7 requires PHP >= 8.5, Symfony ^8.2, Doctrine ORM ^3.8 and DBAL ^4.6. It is a major release with BC breaks:
go through the [checklist](#checklist) first, then read the sections that apply to your installation. Sections
marked "BC break" need a change on your side; the others describe changed behaviour.

## Checklist

1. **Stop the scheduler before you deploy** (`php bin/console scheduler:stop`): its PID file moved and is locked now,
   the new version does not see a scheduler started by the old one, see
   [PID file](#security-pid-file-of-schedulerstart-moved-out-of-the-temp-directory-bc-break) and
   [PID file lock](#pid-file-lock-of-schedulerstart).
2. **Update the packages**: `composer require dukecity/command-scheduler-bundle:^7.0`. `symfony/security-csrf` and
   `symfony/clock` are required now; enable `framework.csrf_protection`, see
   [CSRF protection](#security-csrf-protection-for-list-actions-bc-break).
3. **Update the database schema**, see [Database](#database).
4. **Install the assets again**: `php bin/console assets:install` (jQuery and select2 were removed, new scripts).
5. **Check the configuration**: remove `ping_back_provider`; the default `log_path` changed
   ([log files](#command-log-files-moved-to-varlogcommand-scheduler-bc-break)); `lock_timeout` is validated;
   the GUI and the API require [`ROLE_ADMIN`](#security-the-gui-and-the-api-require-role_admin-bc-break) (`access_role`).
6. **Check the existing scheduled commands**:
   - commands that are [dangerous](#security-dangerous-commands-are-excluded-by-default) or
     [excluded](#security-excluded-commands-are-not-executed) stop running;
   - [log files with a directory](#security-stricter-logfile-validation) are refused;
   - commands that [never ran](#schedule-never-executed-commands-run-next-execution-matches-the-scheduler) run at
     their first cron match now: disable those that must not run;
   - [invalid schedules](#invalid-schedules) are skipped and reported.
7. **Switch API clients and uptime checks** to [API v2](#api-v2-api-v1-removed-bc-break) (the monitor endpoint has a
   new URL, status code and body), use `GET` for read-only routes ([HTTP methods](#http-methods-of-the-routes-bc-break)).
   Wrappers of `scheduler:execute` must accept its [exit code 1](#schedulerexecute-exit-code-bc-break).
8. **Custom code and templates**: if you extend the entity, use the bundle's services or events, or override its
   templates, read [Code](#code-classes-services-and-the-entity) and [GUI](#gui).
9. **Start the scheduler** again (`scheduler:start`, cron job or `symfony_scheduler`).

## Database

New columns of the table `scheduled_command` (existing rows keep working, the defaults keep the former behaviour):

| Column | Type | Default | Feature |
|---|---|---|---|
| `tags` | JSON, nullable | `NULL` (no tags) | tags |
| `timeout` | integer, nullable | `NULL` (`process_timeout` / `lock_timeout`) | timeout per command |
| `catch_up` | boolean | `true` | missed-run policy |
| `defined_in_code` | boolean | `false` | `scheduler:sync` |
| `retries`, `retry_delay` | integer | `0`, `60` | retries |
| `retry_count`, `retry_at` | integer, datetime (nullable) | `0`, `NULL` | retry state |

The columns `created_at` and `last_execution` are mapped as `datetime_immutable` (no schema change).

With `execution_history`: the new table `scheduled_command_execution`, including its column `output` (TEXT, nullable).

With [`register_migrations`](#migrations-of-the-bundle) the bundle's migrations add what is missing:

| Migration | Adds |
|---|---|
| `Migrations\Core\Version20261222000000` | the table `scheduled_command`, or its missing columns and indexes (`tags`) |
| `Migrations\Core\Version20261223000000` | `timeout`, `catch_up` |
| `Migrations\Core\Version20261224000000` | `defined_in_code` |
| `Migrations\Core\Version20261225000000` | `retries`, `retry_delay`, `retry_count`, `retry_at` |
| `Migrations\History\Version20261222000001` | the table `scheduled_command_execution` (only with `execution_history`) |
| `Migrations\History\Version20261224000001` | its column `output` |

```sh
php bin/console doctrine:migrations:migrate
```

Without them, generate your own migration or update the schema:

```sh
php bin/console doctrine:migrations:diff && php bin/console doctrine:migrations:migrate
# or: php bin/console doctrine:schema:update --force
```

## Security and access

### Security: CSRF protection for list actions (BC break)

The list actions `toggle`, `remove`, `execute` and `unlock` (`/command-scheduler/action/{action}/{id}`)
now only accept `POST` requests with a valid CSRF token (token id `dukecity_command_scheduler_action`,
field `_token`). `GET` requests return `405 Method Not Allowed`, invalid tokens `403`, unknown ids `404`.

CSRF protection must be enabled in your application:

```sh
composer require symfony/security-csrf
```

```yaml
# config/packages/framework.yaml
framework:
    csrf_protection: true
```

If you link to these routes yourself (e.g. custom templates or admin integrations), replace the links with
POST forms:

```twig
<form method="post" action="{{ path('dukecity_command_scheduler_action_execute', {'id': command.id}) }}">
    <input type="hidden" name="_token" value="{{ csrf_token('dukecity_command_scheduler_action') }}">
    <button type="submit">Execute</button>
</form>
```

The optional `referer` query parameter of `execute` and `unlock` now only accepts local paths
(starting with a single `/`). Any other value redirects to the list.

### Security: the create / edit form always requires a CSRF token

The form of `/command-scheduler/detail/edit` now enables CSRF protection itself (token id
`dukecity_command_scheduler_detail`), even if `framework.form.csrf_protection` is disabled. Without the
CSRF form extension (`symfony/security-csrf`, `framework.csrf_protection: true`) the page throws a
`LogicException` instead of accepting unprotected submissions.

### Security: dangerous commands are excluded by default

`doctrine:query:sql` / `dbal:run-sql`, `doctrine:query:dql`, `doctrine:database:drop`,
`doctrine:schema:drop`, `doctrine:schema:update`, `doctrine:fixtures:load`, `doctrine:migrations:migrate`,
`doctrine:migrations:execute`, `doctrine:migrations:rollup`, `doctrine:migrations:version`, `translation:push`,
`error:dump` (`--force` deletes any directory), `session:clear`, `scheduler:start`, `scheduler:stop`
and the namespaces `secrets` and `make` are hidden in the UI / API and refused by
`scheduler:execute` (return code -1), independent of `excluded_commands` and the namespace options.
Anyone with access to the GUI could otherwise run arbitrary SQL, read secrets or delete files.
Check existing records: scheduled commands from this list stop running. To schedule some of them anyway:

```yaml
dukecity_command_scheduler:
    allowed_dangerous_commands: [ 'doctrine:migrations:migrate' ]   # exact names
    # allow_dangerous_commands: true                                # all of them, not recommended
```

### Security: more commands are excluded by default

`translation:pull`, `dotenv:dump`, `importmap:require`, `importmap:remove`, `importmap:update`,
`doctrine:migrations:diff`, `doctrine:migrations:generate`, `doctrine:migrations:dump-schema`, `server:dump`,
`scheduler:add`, `scheduler:remove`, `scheduler:delete`, `scheduler:disable`, `scheduler:unlock`,
`scheduler:execute` and `scheduler:execute-immediately` joined the dangerous commands: they change the configuration
or code of the application, never return (blocking all other scheduled commands) or let a scheduled command manage
other scheduled commands. `scheduler:list`, `scheduler:monitor` and `scheduler:test` stay allowed.

Also excluded:

- `debug:container` (`--env-vars`), `debug:config` (`--resolve-env`) and `debug:dotenv` print the values of secrets
  and environment variables into the log file and the execution history;
- `mailer:test` sends a mail with any sender, recipient and content;
- `assets:install` writes into any directory, `translation:extract` rewrites the translation files;
- `messenger:failed:remove` deletes failed messages;
- `server:log` never returns;
- `scheduler:sync` manages other scheduled commands: run it on deployment.

Check existing records; to schedule them anyway, list them in `allowed_dangerous_commands`.

### Security: excluded commands are not executed

Commands outside `excluded_commands` / `excluded_command_namespaces` / `included_command_namespaces` are no
longer only hidden in the UI and API: `scheduler:execute` refuses to run them (also when stored abbreviated,
e.g. `lint:yam`), logs `ScheduledCommand failed` and stores return code -1. This also applies to records created
via `scheduler:add`, a custom admin, fixtures or SQL, and to commands excluded after they had been scheduled.
Check existing records before excluding a command you still want to schedule.

### Security: API respects excluded/included namespaces

The console command details of the API and `CommandParser::getCommandDetails()` /
`getAllowedCommandDetails()` no longer return commands outside the configured
`excluded_command_namespaces` / `included_command_namespaces`.

### New option `included_commands`

An allow list of single command names. If set, only these commands and the commands of
`included_command_namespaces` can be scheduled and executed. Exclusions and the dangerous commands still win.
`CommandParser` has a new last constructor argument `$includedCommands` and a setter `setIncludedCommands()`.

### Security: stricter `logFile` validation

`logFile` must be a plain file name ending with `.log` (letters, digits, `_`, `-`, `.`), e.g. `my-command.log`.
Paths such as `../x.log` or `sub/x.log` are rejected, and the executor only ever writes to
`log_path` + basename. Check existing records for log files containing a directory.

### Security: GUI pages can't be framed by other sites

The list and the create / edit page send `X-Frame-Options: SAMEORIGIN` and
`Content-Security-Policy: frame-ancestors 'self'` (clickjacking). Headers set by your application (e.g. a response
listener or your own CSP) are kept; embedding the GUI on the same origin still works.

### Security: strict Content-Security-Policy of the GUI pages (BC break)

The GUI pages send a strict `Content-Security-Policy` (see the README) instead of only `frame-ancestors 'self'`: scripts,
styles, images and fonts only from your own host, no inline scripts and styles. The templates of the bundle need no
change. If your application sets its own policy, it is kept. Otherwise check:

- your overrides of the bundle's templates, e.g. inline scripts in the block `javascript` or an own layout;
- assets served from another host (`framework.assets.base_urls`);
- a login on another host (SSO): `form-action 'self'` can block the redirect to it after a form was sent with an expired
  session, add that host to `form-action`.

Adapt the policy with the option `content_security_policy`; `null` restores the former header.

### Security: log files are not accessible for other users

The log directory and new log files are created without permissions for others (`0750` / `0640` with the usual umask
`0022`). Existing files and directories keep their permissions. If a log shipper or another user reads them, add it to
the group or create the directory yourself.

### Security: credentials in exception messages are masked

Passwords in DSNs, values like `token=...` and authorization headers in the message of an exception are replaced by
`***` in the log file, the application log, the execution history (GUI, API) and the failure notifications. The stack
trace in the log file no longer contains the arguments of the calls.

### Security: ping back URLs cannot target private networks

Ping back requests (`pingBackUrl`, `pingBackFailedUrl`) to private/internal addresses (localhost,
`10.0.0.0/8`, `192.168.0.0/16`, `169.254.169.254`, ...) are now blocked to prevent SSRF; blocked requests
are logged as `ScheduledCommand: PingBack failed`. If you ping an internal monitoring service, opt in:

```yaml
dukecity_command_scheduler:
    ping_back_allow_private_network: true
```

### Ping back URLs are redacted in the log

Log entries of ping backs (`ScheduledCommand: PingBack success|failed`) only contain scheme, host and port of the
URL (`https://hc-ping.com/***`): path and query usually carry a secret token.

### Translation API: `lang` must be a language code

The cron translation of the API (`/command-scheduler/api/v2/cron-expressions/translate`) only accepts a language code
with an optional region (`en`, `de`, `zh-TW`, `pt_BR`) as `lang`; anything else returns 400. A region without its own translation falls back to the language
(`pt_BR` => `pt`), `lang` in the response is the language of the description; an unknown language returns 422.

The `referer` redirect of `execute` and `unlock` is now relative (`Location: /path`) instead of absolute.

### Security: the GUI and the API require `ROLE_ADMIN` (BC break)

The new option `access_role` (default `ROLE_ADMIN`) is checked by the bundle on every page and API endpoint except
`/command-scheduler/api/v2/monitor`, in addition to your `access_control` rules. Before, an application without such a
rule let everybody schedule console commands. What to do:

- Your users have `ROLE_ADMIN` (also through the role hierarchy): nothing.
- Your `access_control` rule for `/command-scheduler` uses another role: set `access_role` to it, otherwise these
  users get a 403.
- API clients: they need the role as well.
- No `symfony/security-bundle`, or the routes are protected in another way (e.g. by a proxy): set `access_role: null`.
  Without the security bundle the pages fail with a `LogicException` until you do. Console commands are not affected.

```yaml
dukecity_command_scheduler:
    access_role: ROLE_OPS       # or null: no check by the bundle
```

### Security: PID file of `scheduler:start` moved out of the temp directory (BC break)

The PID file moved from `sys_get_temp_dir()/.cron-pid` (shared by all users and applications on the host)
to `%kernel.project_dir%/var/command-scheduler.pid`; configurable with `pid_file`.
`StartSchedulerCommand::PID_FILE` was removed and both commands take the PID file path as constructor argument.

`scheduler:start` creates the file exclusively and refuses to start if the scheduler is already running;
`scheduler:start` and `scheduler:stop` refuse symlinks and files owned by another user.

Stop a daemon started with an older version **before** upgrading (`php bin/console scheduler:stop`),
or remove `/tmp/.cron-pid` afterwards: the new version does not look at the old file.

### Command log files moved to `var/log/command-scheduler/` (BC break)

The default `log_path` changed from `%kernel.logs_dir%` to `%kernel.logs_dir%/command-scheduler` (created on demand).
The log file name is chosen in the GUI, so a scheduled command could write into the application log
(`prod.log`) before. Existing log files stay where they are; set `log_path: '%kernel.logs_dir%'` to keep the
old location (not recommended).

## Scheduling and execution

### Schedule: never executed commands run, next execution matches the scheduler

`scheduler:execute` and the displayed next execution now use the same rule (`Dukecity\CommandSchedulerBundle\Schedule\CronSchedule`):
the next run is the first cron match after the last execution or, if the command never ran, after its creation.

- A command that never ran was scheduled from "now" on every `scheduler:execute` and therefore **never ran**.
  It now runs at its first cron match after `createdAt`. Rows without `lastExecution` and without `createdAt`
  (created before the column existed and never executed) run on the next `scheduler:execute`.
  Disable such commands before upgrading if they must not run.
- `getNextRunDate()` (list, `next_execution` of the API, `scheduler:list`, `scheduler:monitor`)
  returns the current time for overdue commands (a missed run is caught up on the next `scheduler:execute`)
  instead of the next cron match after now.
- `DueCommands`, `SchedulerMonitor` and `ScheduledCommandLocker` take an optional `Psr\Clock\ClockInterface`
  (the bundle wires the `clock` service).

### Invalid schedules

Cron expressions that parse but never match a date (e.g. `0 0 30 2 *`, February 30th) are rejected by the
`CronExpression` constraint (new message option `neverMatchesMessage`). Commands stored with such an expression (or an
invalid one) are skipped by `scheduler:execute`, reported by `scheduler:monitor` and the monitor endpoint, and shown as
"invalid schedule" in the list. `ScheduledCommandInterface::getNextRunDate()` returns `null` for them instead of
throwing; `CronSchedule::isValid()` tells them apart from disabled or locked commands. Check your existing commands:

```sh
php bin/console scheduler:list   # "invalid schedule" in the NextExecution column
```

### Commands no longer due are skipped (`ExecutionStatus::Skipped`)

`scheduler:execute` selects the due commands once and runs them one after the other. When a command's turn comes,
its current row is checked: a command that was disabled, rescheduled, removed or run by another scheduler since then
is skipped (`ExecutionStatus::Skipped`, return code `ExecutionResult::RETURN_CODE_SKIPPED` (-3), never stored). Like a
locked command, it is no failure for the exit code.

- `CommandSchedulerExecution::execute()` has a new optional argument `bool $onlyIfDue = false`; `scheduler:execute`
  passes `true`. Without it (your own explicit runs) the schedule is not checked, as before.
- New `ScheduledCommandLocker::tryAcquire(command, onlyIfDue)` returns the locked command or the reason
  (`ExecutionStatus::Locked` / `Skipped`); `acquire()` is unchanged. A command removed before it was locked is
  `Skipped` (was: "locked").
- If you `match` on `ExecutionStatus` without a `default` arm, add `ExecutionStatus::Skipped`.

### "Execute immediately"

- The list refuses "Execute" for a disabled command (the button is hidden); `scheduler:execute-immediately` already
  skipped them.
- The flag is reset when a run starts (`ScheduledCommandLocker::tryAcquire()`), not when it ends (`release()` no
  longer touches it): a request made during the run runs the command once more.

### `scheduler:execute` exit code (BC break)

`scheduler:execute` exits with `1` if a scheduled command failed (non-zero return code or exception), was not
allowed or not found; previously it always exited with `0`. A command skipped because it is locked by another
process is no failure. If a wrapper (cron, systemd, CI) treats a non-zero exit code as an error of the scheduler
itself, adjust it, or rely on it to get notified about failed commands.

### `scheduler:execute` lock per application

The lock against parallel `scheduler:execute` runs had the same name for every application on a server: they blocked
each other ("The command is already running in another process."). It now belongs to the application and environment
(`%kernel.cache_dir%`). A scheduled command is still never run twice at the same time: it has its own lock in the
database.

### Scheduler daemon and monitor

- `scheduler:start` stops after the current run on SIGTERM / SIGINT (`scheduler:stop` sends SIGINT, which used to
  kill a running command), and has the options `--time-limit`, `--memory-limit` and `--max-runs`.
  `StartSchedulerCommand` has a new optional constructor argument `?Symfony\Component\Clock\ClockInterface` (after `$pidFile`);
  `symfony/clock` is now required.
- A failing `scheduler:execute` run no longer stops `scheduler:start`: the error is logged and the next minute runs as
  usual. An entity manager closed by a run is reset before the next one. `StartSchedulerCommand` has three more
  optional constructor arguments for this, after the clock:
  `?Psr\Log\LoggerInterface $logger`, `?Doctrine\Persistence\ManagerRegistry $managerRegistry` and
  `string $managerName = 'default'`. Only relevant if you create the command yourself: pass the registry and the
  name of the entity manager of the bundle (option `doctrine_manager`), otherwise a closed entity manager can't be
  reset and every following run fails (an error is logged).
- New `Service\SchedulerMonitor` (`check(): MonitorReport`, `notify()`): the health check of `scheduler:monitor` and
  the `/command-scheduler/api/v2/monitor` endpoint.
  - `MonitorCommand::__construct(SchedulerMonitor, DateTimeFormatter, array $receiver, string $mailSubject, bool $sendMailIfNoError)`
    (no longer the event dispatcher, the lock timeout and the store).

### Deprecated: background mode of `scheduler:start`, `scheduler:stop`

`scheduler:start` without `--blocking` (forked into the background) and `scheduler:stop` trigger a deprecation and
print a warning on stderr; they will be removed in 8.0, with the option `pid_file`. Nothing restarts the background
process when it dies. Run `scheduler:start --blocking` under a process manager (systemd, supervisor, a container
restart policy) and stop it with SIGTERM, or use a cron job (`scheduler:execute`) or the option `symfony_scheduler`.
See "Running the scheduler" in the README. `--blocking` stays supported.

### PID file lock of `scheduler:start`

The forked scheduler holds an exclusive lock (`flock`) on its PID file. `scheduler:start` and `scheduler:stop` treat a
PID file without lock as stale: start replaces it, stop removes it without sending a signal.

A scheduler started with an older version holds no lock, so a new `scheduler:start` would not see it and start a
second one. **Restart the scheduler when you upgrade**: `scheduler:stop` (it removes the file, the old scheduler
notices within a second and stops), then `scheduler:start`. The PID file must be on a file system that supports
`flock` (local disk, not NFS).

### Process isolation

New options `process_isolation` (default `false`), `console_path` and `process_timeout`, see the README.
`CommandSchedulerExecution` has a new optional last constructor argument `?ProcessCommandRunner`.

### `lock_timeout` is validated

`lock_timeout` must be `false` (default: locked commands never time out) or a positive number of seconds
(also as numeric string, e.g. from an env var); `0` / `null` mean `false`, anything else is rejected.
`scheduler:unlock` now uses the configured `lock_timeout` when `--lock-timeout` is not given (previously always
one hour); without both it still defaults to one hour.

### Runtime in the log

The `runtime` of the `ScheduledCommandPostExecution` log entry is the total runtime in seconds (float), e.g. `125.5`,
instead of the seconds part of the interval as a string (`"05 seconds"`). `getDuration()` on `ExecutionProfile` and
`SchedulerCommandPostExecutionEvent` returns it.

### New command `scheduler:enable`

`scheduler:enable my-command` or `scheduler:enable --all` enables disabled commands. Like the other scheduler
management commands it is in `CommandPolicy::DANGEROUS_COMMANDS`: it can't be scheduled.

## Monitoring

### Monitor endpoint only returns the number of failed commands (BC break)

The monitor endpoint is often exposed to external uptime checks. It now only returns the number of failed commands
instead of name, command, tags and state of every failed command. Its URL and status code changed too, see
[API v1 removed](#api-v2-api-v1-removed-bc-break). To get the list of failed commands back:

```yaml
dukecity_command_scheduler:
    monitor_endpoint_details: true
```

Even then arguments and log files are never returned (they may contain secrets or internal paths); use the
protected `/command-scheduler/api/v2/commands` if you need them.
The endpoint now also reports failure (HTTP 503) when exactly one command failed or is locked (previously only 2+).

### Monitor reasons and notification text

The notification and the `SchedulerCommandFailedEvent::getMessage()` lines changed from
`name: returncode -1, locked: , last execution: ...` to `name: failed, last return code: -1, last execution: ...`;
the reason is `failed`, `lock timed out` or `invalid schedule`. Adjust filters or parsers that rely on the old text.
The API v2 monitor (`monitor_endpoint_details`) can return the reason `invalid_schedule`.

The monitor records why it reports a command: `MonitorReport::reasonOf($command)`,
`SchedulerCommandFailedEvent::getReason($command)` / `getReasons()` (new optional second constructor argument) and
the new optional third argument of `CronMonitorNotification`. `MonitorReason::of($command)` only guesses from the
state of the command (a locked command whose last run failed counts as failed: it may simply be running); use it
only without a report.

### Stale locks are reported without `lock_timeout`

With `lock_timeout: false` (the default) the monitor ignored locked commands. A command left locked by a crash
(`kill -9`, out of memory, a fatal error without `process_isolation`) never ran again, and nobody was told. The
monitor now reports locks older than one day (`SchedulerMonitor::DEFAULT_STALE_LOCK`) as "lock timed out". Commands
that legitimately run longer than a day: set `lock_timeout` to more than their runtime. Unlocking
(`scheduler:unlock`) is unchanged.

### `monitor_mail_subject`

Only `%s` (1st: hostname, 2nd: date) and `%%` are replaced, any other `%` is kept as it is. Previously the subject
went through `sprintf()`, and e.g. `Cron 100%` made `scheduler:monitor` fail.

## GUI

### GUI assets: no jQuery and select2 (BC break for template overrides)

The GUI no longer ships jQuery 3.7.1, select2, Popper and the unused Bootstrap files (grid, reboot, unminified CSS,
source maps). The command select of the edit form gets its search field from `js/command-select.js`
(`<select data-command-filter>`). Bootstrap is updated to 5.3.9, Bootstrap Icons to 1.13.2. Run
`assets:install` again.

If you override the bundle templates and use `$`, `jQuery` or `.select2()` in them, load jQuery yourself or switch to
plain JavaScript. The layout has a new block `javascript_files` for script tags.

### GUI without inline JavaScript and styles (Content-Security-Policy)

The templates no longer contain inline scripts, `onsubmit` handlers or `style` attributes, so the GUI works with a
Content-Security-Policy without `'unsafe-inline'` (see the README). The list page script moved to `js/list.js`, the
confirm dialogs of the list actions are `data-confirm` attributes handled by `js/confirm.js` (loaded by the layout),
the inline styles became classes in `css/custom.css`. Run `assets:install` again.

Template overrides: the `javascript` block of the layout still works but is rendered as an inline script, which
needs `'unsafe-inline'` or a nonce; put your code in a file and load it in the `javascript_files` block instead.
An override of `List/index.html.twig` that kept the old `onsubmit="return confirm(...)"` attributes keeps working
only with `'unsafe-inline'`; use `data-confirm="..."`.

### Edit form: changes made meanwhile are not overwritten

The edit form of an existing command has a hidden field `fingerprint` (a hash of the edited values). If somebody else
changed one of them while the form was open, saving shows an error instead of overwriting the change. Forms opened
before the upgrade must be reloaded once. Custom templates for the form must render the form errors
(`form_errors(form)`) to show the message.

### The name of an existing command can't be changed

The name field of the edit form is disabled (it was only `readonly` in the HTML, a crafted request could still change
it). To rename a command, create a new one and remove the old one, or change it in the database.

### `/command-scheduler/detail/edit/{id}`

An unknown or non-numeric id returns 404 instead of an empty "new" form.

## HTTP API and routes

### API v2, API v1 removed (BC break)

New read-only JSON API under `/command-scheduler/api/v2` (`ApiV2Controller`), see the README. It replaces the
v1 endpoints, which were removed together with `ApiController` and the routes `dukecity_command_scheduler_monitor` and
`dukecity_command_scheduler_api_*` (without `v2`); the old URLs return 404. Switch your clients and **uptime checks**:

| v1 | v2 |
|---|---|
| `/command-scheduler/api/list` (keyed by name, `B_LOCKED`, `DH_LAST_EXECUTION` as DateTime object) | `/command-scheduler/api/v2/commands` (list, snake_case, ISO 8601) |
| `/command-scheduler/monitor` (417, `{"FAILED": n}`) | `/command-scheduler/api/v2/monitor` (503, `{"status", "failed", "checked_at"}`) |
| `/command-scheduler/api/console_commands` | `/command-scheduler/api/v2/console-commands` |
| `/command-scheduler/api/console_commands_details/{commands}` | `/command-scheduler/api/v2/console-commands/details?names=...` |
| `/command-scheduler/api/trans_cron_expression/{expr}/{lang}` (`status` -1 / -2) | `/command-scheduler/api/v2/cron-expressions/translate?expression=...&lang=...` (422) |

If uptime checks reach the monitor through a `PUBLIC_ACCESS` rule, replace it with one for
`^/command-scheduler/api/v2/monitor$`.

### API v2: `invalid_schedule`

Commands have a new boolean field `invalid_schedule`.

### HTTP methods of the routes (BC break)

Every route now names its HTTP methods; other methods get `405 Method Not Allowed` with an `Allow` header:

- `GET`/`HEAD`: the list, history and all API endpoints (including the monitor)
- `GET`/`HEAD`/`POST`: the edit form (`/command-scheduler/detail/edit`, `/command-scheduler/detail/edit/{id}`)
- `POST`: the list actions (unchanged)

Before, the list, the monitor and the API answered any method. If a health check or script calls the monitor or the
API with `POST`, switch it to `GET`.

## Code: classes, services and the entity

### Entity interface (BC break)

`ScheduledCommandInterface` only describes the scheduled command:

- removed `setId()` (the id is generated by Doctrine), `getDisabled()`, `getLocked()`, `getExecuteImmediately()`
  (use `isDisabled()`, `isLocked()`, `isExecuteImmediately()`), `getCronExpressionTranslated()` and `__toString()`
  (the interface extends `\Stringable`).
- `getName()`, `getCommand()` and `getCronExpression()` return `string` (`''` for a new entity, it used to be an
  error for name and command), `isDisabled()` and `isLocked()` return `bool`.

`BaseScheduledCommand` follows the interface. `getCronExpressionTranslated()` was removed from it as well: use the
Twig filter `{{ command.cronExpression|cron_translate }}` or `CronExpressionExtension::translate()`.
Custom entities that override these getters must use the new return types.

`SchedulerCommandPostExecutionEvent`: the profiling is an `ExecutionProfile` (`getProfile()`, with `startRun`,
`endRun`, `getRuntime()`). `getProfiling()` and the profiling array constructor argument were removed: pass an
`ExecutionProfile`.

### `DateTimeImmutable` for `createdAt` and `lastExecution` (BC break)

The mutable Doctrine `datetime` type is deprecated (doctrine/dbal). The columns `created_at` and `last_execution`
are now mapped as `datetime_immutable`; the database schema does not change.

`ScheduledCommandInterface` / `BaseScheduledCommand`:

- `getCreatedAt(): ?\DateTimeImmutable`, `setCreatedAt(\DateTimeImmutable $createdAt)`
- `getLastExecution(): ?\DateTimeImmutable`, `setLastExecution(\DateTimeImmutable $lastExecution)`

Pass `\DateTimeImmutable` instances (e.g. `\DateTimeImmutable::createFromMutable($date)`) and update the signatures
of custom entities overriding these methods. The signature of `getNextRunDate()` is unchanged (see below for its result).

### New entity fields

`ScheduledCommandInterface` got methods for the new columns (see [Database](#database)); custom entities extending
`BaseScheduledCommand` inherit the fields, custom implementations of the interface must add them:

- `getTags()`, `setTags()`, `hasTag()`
- `getTimeout()`, `setTimeout()`, `isCatchUp()`, `setCatchUp()`
- `isDefinedInCode()`, `setDefinedInCode()`
- `getRetries()`, `setRetries()`, `getRetryDelay()`, `setRetryDelay()`, `getRetryCount()`, `setRetryCount()`,
  `getRetryAt()`, `setRetryAt()`

Optional new arguments:

- `ProcessCommandRunner::run()`: last argument `?int $timeout`.
- `CronSchedule::getScheduledRunDate()`: `?DateTimeInterface $now`.
- `ScheduledCommandLocker::release()`: `bool $retryable` (schedules a retry).
- `ExecutionHistory::record()` and `ScheduledCommandExecution::fromResult()`: `?string $output`.
- `SchedulerCommandPostExecutionEvent`: last constructor argument `?string $output`, `getOutput()`.

With `execution_history` enabled, the exception trace of a failed in-process command is written to the log file only
(not to the stored output); the log file content is unchanged.

### `ScheduledCommandStore` replaces `ScheduledCommandQueryService` and `ScheduledCommandRepository` (BC break)

`Dukecity\CommandSchedulerBundle\Service\ScheduledCommandStore` reads and writes scheduled commands with the configured
entity class and entity manager: `find()`, `findByName()`, `findAll()` (enabled first, then by priority),
`findEnabledCommand()`, `findLockedCommand()`, `findFailedCommand()`, `findForUpdate()`, `save()`, `remove()`,
`flush()` and `clear()`. It only stores; the rules live elsewhere:

| Former method (`ScheduledCommandQueryService` / repository) | Now |
|---|---|
| `findEnabledCommand()`, `findLockedCommand()`, `findFailedCommand()` | `ScheduledCommandStore`, same names |
| `findCommandsToExecute()` | `DueCommands::find()` |
| `findFailedAndTimeoutCommands($lockTimeout)` | `SchedulerMonitor::check()` (also reports invalid schedules) |
| `getNotLockedCommand()` | `ScheduledCommandLocker::acquire()` (uses `ScheduledCommandStore::findForUpdate()`) |
| `findAllSortedByNextRuntime()` | no replacement (sort by `getNextRunDate()`) |

- `ScheduledCommandQueryService` and `Repository\ScheduledCommandRepository` were removed: the bundle entity uses
  Doctrine's default repository.
- Locking moved to `ScheduledCommandLocker` (`acquire()`, `release()`, `unlock()`); the lock timeout rule is
  `Schedule\LockTimeout::isExpired()`, the due rule `Schedule\CronSchedule::isDue()`.
- `ExecuteCommand::__construct(CommandSchedulerExecution, DueCommands, string $env)` (was `ScheduledCommandStore`).

### Scheduled commands are validated on every write path

The create form of the GUI now validates new commands completely (previously only the unique name).
`scheduler:add` validates like the GUI and fails with the violations instead of storing invalid commands.
The new constraint `AllowedCommand` on `BaseScheduledCommand::$command` requires an existing console command (exact
name) that the excluded/included/dangerous commands configuration allows. It applies wherever the entity is validated,
e.g. in EasyAdmin. Commands stored before that violate it can't be saved in the GUI until they are fixed;
`scheduler:execute` refused to run them already.

Create and update scheduled commands in your own code with `ScheduledCommandManager::create()` / `update()`: they
validate (throwing `Exception\InvalidScheduledCommandException` with the violations), store, and `create()` dispatches
`SchedulerCommandCreatedEvent`. Names are unique for custom entities too.

### `CommandPolicy` and an immutable `CommandParser` (BC break)

The allow / deny rules moved to `Dukecity\CommandSchedulerBundle\Service\CommandPolicy` (`isCommandAllowed()`,
`assertCommandAllowed()`, `DANGEROUS_COMMANDS`, `DANGEROUS_NAMESPACES`, static `isNamespacingValid()`).

- `CommandParser::__construct(CommandLoaderInterface $commandLoader, CommandPolicy $policy)`, no longer the kernel and
  the option arrays.
- `CommandParser::setExcludedNamespaces()`, `setIncludedNamespaces()`, `setExcludedCommands()` and
  `setIncludedCommands()` were removed: a shared service must not allow relaxing the security configuration at
  runtime. Create a `new CommandParser($loader, new CommandPolicy(...))` for other rules.
- `CommandParser::DANGEROUS_COMMANDS` / `DANGEROUS_NAMESPACES` and `isNamespacingValid()` were removed: use
  `CommandPolicy::DANGEROUS_COMMANDS` / `DANGEROUS_NAMESPACES` / `CommandPolicy::isNamespacingValid()`.
- `scheduler:execute` throws `Exception\CommandNotAllowedException` (a `RuntimeException`) internally for
  commands that are not allowed.

### `ExecutionResult` instead of magic return codes

`CommandSchedulerExecution::execute()` returns an `ExecutionResult`: `status` (`ExecutionStatus::Succeeded`,
`Failed`, `Locked`, `Skipped`, `NotAllowed`, `CommandNotFound`, `Error`), `exitCode` (null if the command didn't run) and
`exception`. `getReturnCode()` gives the former int (`RESULT_ERROR` / `RESULT_LOCKED`). `executeCommand()` was
removed: use `execute(...)->getReturnCode()`. `SchedulerCommandPostExecutionEvent` has a new optional last constructor
argument and `getExecutionResult()`.

### `SchedulerCommandSubscriber` split (BC break)

The bundle's subscriber did three things; each is its own subscriber now:

- `SchedulerCommandSubscriber::__construct(LoggerInterface)`: only logs (created, execution started / finished).
  It no longer handles `SchedulerCommandFailedEvent` / `SchedulerCommandMonitorOkEvent` and takes neither the
  entity manager (unused) nor the HTTP client / notifier / options.
- `PingBackSubscriber`: the ping backs after an execution. Requests time out after 10 seconds
  (`PingBackSubscriber::DEFAULT_TIMEOUT`), a slow endpoint no longer holds up the following scheduled commands.
- `MonitorNotificationSubscriber`: the `scheduler:monitor` notifications to `monitor_mail`.

`SchedulerCommandSubscriber::redactUrl()` was removed: use `PingBackSubscriber::redactUrl()`.
If you extended `SchedulerCommandSubscriber` (as the former docs example did), implement `EventSubscriberInterface`
instead, see `Resources/doc/integrations/events/CustomSchedulerCommandSubscriber.php`.

The option `ping_back_provider` was never used and was removed: delete it from your configuration.

### Ping backs: `PingBackSender`, option `ping_back_async`

The HTTP request of the ping backs moved from `PingBackSubscriber` to the new service `PingBack\PingBackSender`
(`send()`, `redactUrl()`, `DEFAULT_TIMEOUT`); `PingBackSubscriber::redactUrl()` and `DEFAULT_TIMEOUT` still work.
If you create `PingBackSubscriber` yourself, its constructor changed (BC break):

```php
// before
new PingBackSubscriber($logger, $httpClient, $pingBack, $pingBackFailed, $allowPrivateNetwork, $timeout);
// after
new PingBackSubscriber(new PingBackSender($logger, $httpClient, $allowPrivateNetwork, $timeout), $pingBack, $pingBackFailed, $messageBus, $logger);
```

The new option `ping_back_async` sends the ping backs with Symfony Messenger (see the README).

### Private services (BC break)

The bundle's services are private and no longer autowired implicitly (every argument is explicit). Inject them,
e.g. `ScheduledCommandStore`, `ScheduledCommandManager`, `CommandSchedulerExecution`, `CommandParser`; they are
registered under their class name, so autowiring by type works. `$container->get()` works only for the controllers.

`log_path: false` (or `null` / `''`) disables the log files of the scheduled commands. An empty log path used to
become `/` and the scheduler tried to write the log files into the file system root.

### Changed constructors and services

Only relevant if you extend or instantiate these classes yourself (the bundle's service definitions are updated):

- `CommandSchedulerExecution`: `__construct(KernelInterface, string $logPath, ?LoggerInterface, EventDispatcherInterface, ManagerRegistry, string $managerName, ScheduledCommandStore, ScheduledCommandLocker, ?CommandPolicy = null, ?ProcessCommandRunner = null, ?ExecutionHistory = null)`
  (the log path instead of the parameter bag)
  (`$scheduledCommandClass` and the former last argument `ScheduledCommandQueryService` were removed).
  A command locked by another process is not run (`RESULT_LOCKED`, -2); unknown commands, invalid arguments and
  exceptions give `RESULT_ERROR` (-1).
- `ExecuteCommand`: now `__construct(CommandSchedulerExecution, DueCommands, string $environment, string $cacheDir)`. The scheduled
  commands run in `%kernel.environment%` (the environment of `scheduler:execute`); previously the environment fell back
  to `test` when the `--env` option was not available (e.g. a command tester or a custom console application).
- `MonitorCommand`: removed `ManagerRegistry`, `$managerName` and `$scheduledCommandClass`; `ScheduledCommandStore` (last argument) is required.
- `StartSchedulerCommand`: now `__construct(ScheduledCommandStore, string $pidFile, ?ClockInterface = null, ?LoggerInterface = null, ?ManagerRegistry = null, string $managerName = 'default')`
  (see "Scheduler daemon and monitor"); `StopSchedulerCommand`: new required `$pidFile`.
- `AddCommand`: `__construct(ScheduledCommandManager, ScheduledCommandFactory)`; `RemoveCommand`, `DisableCommand`,
  `ExecuteImmediatelyCommand`: `__construct(ScheduledCommandStore)`; `ListCommand`: `__construct(ScheduledCommandStore, DateTimeFormatter)`;
  `UnlockCommand`: `__construct(ScheduledCommandStore, ScheduledCommandLocker, int|false $lockTimeout)`.
  (`ManagerRegistry`, `$managerName` and `$scheduledCommandClass` were removed.)
- Controllers get their dependencies through the constructor; all setters were removed
  (`setManagerRegistry()`, `setManagerName()`, `getManagerName()`, `getDoctrineManager()`, `setTranslator()`,
  `setScheduledCommandClass()`):
  - `AbstractBaseController::__construct(ScheduledCommandStore)`, `getStore()`
  - `ListController::__construct(ScheduledCommandStore, ScheduledCommandLocker, TranslatorInterface, ?ExecutionHistory = null)`
  - `DetailController::__construct(ScheduledCommandStore, ScheduledCommandFactory, ScheduledCommandManager, TranslatorInterface)`
- `MonitorCommand`, `UnlockCommand` and `SchedulerMonitor`
  take `int|false` as lock timeout (`false`: no timeout).
- `ScheduledCommandType`: `$scheduledCommandClass` is required.
- `DependencyInjection\Compiler\ScheduledCommandMappingPass` was removed: the bundle registers its entity mapping only
  if the parameter `dukecity_command_scheduler.default_entity_mapping` exists, which the extension sets without a
  custom `scheduled_command_class`.

## Optional features

### Migrations of the bundle

New option `register_migrations` (default `false`, requires DoctrineMigrationsBundle): registers the migrations of the
bundle (namespaces `Dukecity\CommandSchedulerBundle\Migrations\Core` and, with `execution_history`,
`...\Migrations\History`), see the README. On an existing installation they only add what is missing, e.g. the
`tags` column; a table created with another naming strategy is refused instead of getting duplicate columns.

### Execution history

New option `execution_history` (default disabled), see the README. Enabling it maps the new entity
`Entity\History\ScheduledCommandExecution` (table `scheduled_command_execution`): create it with a migration first.

- `CommandSchedulerExecution` has a new optional last constructor argument `?ExecutionHistory`.
- `ListController` has a new optional last constructor argument `?ExecutionHistory`.
- If you map the bundle's `Entity` directory yourself (instead of relying on the bundle), exclude `Entity/History` or
  the table is part of your schema even with the option disabled.

### More new features

All opt-in or without effect on existing commands, see the README:

- [Scheduled commands defined in code](README.md#scheduled-commands-defined-in-code): `#[AsScheduledCommand]`, option
  `scheduled_commands`, `scheduler:sync`. Existing commands are not defined in code: the sync never changes them,
  unless a definition has the same name.
- [Symfony Scheduler](README.md#symfony-scheduler): option `symfony_scheduler` instead of a cron job or
  `scheduler:start`.
- [Timeout and missed runs per command](README.md#timeout-and-missed-runs-per-command): existing commands get
  `timeout = NULL` (the options `process_timeout` / `lock_timeout` apply) and `catch_up = true` (missed runs are caught
  up once, as before).
- [Retries](README.md#retries): existing commands keep 0 retries.
- [Failure notifications](README.md#monitoring): option `failure_notification`.
- [Asynchronous ping backs](README.md#ping-backs): option `ping_back_async`.
- Tags: label commands in the GUI; existing rows keep `NULL`, which reads as "no tags".
- `execution_history.output_length`: the end of the output of each execution (default 4000 characters, `0`: none).

# Upgrade to 6.0

## Database

There are new fields for the database.
Please run migrations. (see README.md)

```sh
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

## Migrating to a Custom Entity

Version 6 introduces extensible entity architecture. If you want to extend the ScheduledCommand entity with custom fields:

**Important:** Custom entities MUST extend `BaseScheduledCommand`. Implementing only `ScheduledCommandInterface` is not supported, as validation constraints and ORM mappings are defined on the base class.

1. **Create your custom entity** extending `BaseScheduledCommand`:

```php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Dukecity\CommandSchedulerBundle\Entity\BaseScheduledCommand;

#[ORM\Entity]
#[ORM\Table(name: 'scheduled_command')]
class MyScheduledCommand extends BaseScheduledCommand
{
    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $customField = null;

    // getters/setters...
}
```

2. **Configure the bundle** to use your entity:

```yaml
# config/packages/dukecity_command_scheduler.yaml
dukecity_command_scheduler:
    scheduled_command_class: App\Entity\MyScheduledCommand
```

3. **Create a migration** for any custom columns:

```sh
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

**Note:** When you configure a custom entity class, the bundle automatically excludes its default `ScheduledCommand` entity from Doctrine mappings to prevent table name conflicts.

**Important:** The base table structure (`scheduled_command`) is unchanged, so your existing data will continue to work with your custom entity class. Only custom fields you add require a migration.
