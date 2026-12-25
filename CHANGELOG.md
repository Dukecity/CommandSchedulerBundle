### Version 7.0.0 (unreleased)

Requires PHP >= 8.5, Symfony ^8.2, Doctrine ORM ^3.8 and DBAL ^4.6; `symfony/security-csrf` and `symfony/clock` are required. Upgrading: start with the [checklist in UPGRADE.md](UPGRADE.md#checklist).

#### BC breaks

- New `ScheduledCommandStore`: the only service reading and writing scheduled commands (configured entity class and entity manager); commands and controllers use it instead of their own repository lookups. `ScheduledCommandQueryService` and the custom `ScheduledCommandRepository` were removed (BC break, see UPGRADE)
- New `CommandPolicy`: the immutable allow / deny rules, used by the GUI, the API, the constraint and `scheduler:execute`. `CommandParser` lists and describes the allowed commands; its setters were removed, so the configuration can't be relaxed at runtime (BC break, see UPGRADE)
- Controllers use constructor injection instead of setters (BC break, see UPGRADE)
- Split `SchedulerCommandSubscriber` into `SchedulerCommandSubscriber` (logging), `PingBackSubscriber` and `MonitorNotificationSubscriber`; ping back requests time out after 10 seconds; the unused option `ping_back_provider` was removed (BC break, see UPGRADE)
- Services are private and every argument is wired explicitly; `CommandChoiceType` depended on implicit autowiring (BC break, see UPGRADE)
- Slim `ScheduledCommandInterface`: no `setId()`, no duplicate `get*()` boolean getters, no display helpers, non-nullable `string`/`bool` return types (BC break, see UPGRADE)
- New `SchedulerMonitor` / `MonitorReport`: one health check for `scheduler:monitor` and the monitor endpoint (BC break for the `MonitorCommand` constructor, see UPGRADE)
- Remove API v1 (BC break): `ApiController`, `/command-scheduler/monitor`, `/command-scheduler/api/list`, `/api/console_commands`, `/api/console_commands_details`, `/api/trans_cron_expression` and their routes; switch clients and uptime checks to API v2 (see UPGRADE)
- Routes: read-only pages and API endpoints (list, monitor, API) are GET/HEAD only, the edit form GET/HEAD/POST; other methods get 405 (see UPGRADE)
- Remove all deprecated code: `CommandParser::DANGEROUS_*` / `isNamespacingValid()`, `SchedulerCommandSubscriber::redactUrl()` (see UPGRADE)
- Remove `ScheduledCommandMappingPass`: the bundle entity mapping is only registered without a custom `scheduled_command_class` (`DoctrineOrmMappingsPass` enabled parameter)
- `createdAt` and `lastExecution` are `DateTimeImmutable` (mutable Doctrine `datetime` type is deprecated), see UPGRADE
- New `CommandSchedulerExecution::execute()` returns an `ExecutionResult` (status: succeeded, failed, locked, not allowed, command not found, error; exit code; exception), also available in `SchedulerCommandPostExecutionEvent::getExecutionResult()`; `scheduler:execute` reports why a command did not run. `executeCommand()` (int return code) was removed
- New Twig filter `cron_translate`; `getCronExpressionTranslated()` was removed
- `SchedulerCommandPostExecutionEvent`: `ExecutionProfile` value object (`getProfile()`), `getProfiling()` was removed; the event no longer redeclares the command property
- `ScheduledCommandStore` only stores: due commands moved to `DueCommands`, the failed/timeout/invalid-schedule checks to `SchedulerMonitor`, the clock to the services that need it; `getNotLockedCommand()` removed (see UPGRADE)
- `scheduler:execute` exits with 1 if a scheduled command failed, was not allowed or not found (a command locked by another process is no failure), see UPGRADE
- GUI: drop jQuery, select2 and Popper (the command select gets a vanilla search field), remove unused Bootstrap files and source maps (Resources/public: 3.2 MB → 1.0 MB), Bootstrap 5.3.9 and Bootstrap Icons 1.13.2; versions, licenses and checksums of the vendored assets in `Resources/vendor-assets.json` (see UPGRADE)

#### Deprecations

- The background mode of `scheduler:start` (without `--blocking`), `scheduler:stop` and the option `pid_file` are deprecated, removed in 8.0: run `scheduler:start --blocking` under a process manager, a cron job or `symfony_scheduler` (README "Running the scheduler", see UPGRADE)

#### Features

- Option `ping_back_async`: the ping backs are dispatched as `PingBackMessage` (Symfony Messenger) instead of being sent during the scheduler run, failed requests are retried by the transport; the request moved to `PingBack\PingBackSender` (`PingBackSubscriber` constructor changed, see UPGRADE)
- Option `failure_notification`: a notification (Symfony Notifier: e-mail, chat, ...) right after a scheduled command failed (after its last retry), with the end of its output; `SchedulerCommandPostExecutionEvent::getOutput()`
- Retries per scheduled command (`retries`, `retry_delay`): a failed run is retried after the delay by the scheduler, up to N times; GUI, `scheduler:add --retries --retry-delay`, `#[AsScheduledCommand]`, `scheduled_commands`, API v2 (see UPGRADE)
- Execution history: the end of the output of every execution is stored (`execution_history.output_length`, default 4000 characters, also without a log file), shown in the history page, by `scheduler:history --output` and by the API v2; new column `output` (see UPGRADE)
- Scheduled commands defined in code: `#[AsScheduledCommand]` on console commands or the option `scheduled_commands`, created and updated by `scheduler:sync` (`--dry-run`, `--prune`); new column `defined_in_code` (see UPGRADE)
- Translations: the validation messages of the bundle constraints are translated (the unused key `commandScheduler.validation.cron` was removed); missing and wrong translations fixed (nl, es, pt-br, de, fr); the remaining English texts of the list (titles, "Locked" column) and the log file help are translated; a test keeps the files complete
- Timeout and missed-run policy per scheduled command (columns `timeout`, `catch_up`): the process of a command is stopped after its timeout (`process_isolation`), the monitor uses it instead of `lock_timeout`; missed runs can be skipped instead of caught up (see UPGRADE)
- Option `symfony_scheduler`: run the due commands with the Symfony Scheduler (`messenger:consume scheduler_command_scheduler`) instead of a cron job or `scheduler:start`
- Audit log: who created, updated, enabled, disabled, unlocked, removed or requested the execution of a scheduled command (log channel `command_scheduler_audit`, see README)
- Add option `allowed_dangerous_commands`: allow single dangerous commands instead of all of them (`allow_dangerous_commands`)
- Add option `included_commands`: allow list of single commands (adds up with `included_command_namespaces`)
- Implement option `send_ok`: `scheduler:monitor` also notifies if no command failed (new `SchedulerCommandMonitorOkEvent`)
- Add option `excluded_commands` to hide single commands in the UI and API (combinable with the namespace options)
- Add tags: label scheduled commands in the edit form (comma separated), shown as a searchable column with a tag filter in the list, as `TAGS` in `/command-scheduler/api/list` and `/command-scheduler/monitor`, as a column of `scheduler:list` and in the EasyAdmin template (new nullable JSON column `tags`, see UPGRADE)
- Add command `scheduler:execute-immediately` to force one, multiple or all scheduled commands to run on the next `scheduler:execute`
- New option `process_isolation` (with `console_path`, `process_timeout`): every scheduled command runs in its own PHP process, a fatal error / `exit()` / memory leak no longer stops the scheduler or leaves the command locked
- New option `execution_history`: every execution (start, end, status, return code, error message, host) is stored in `scheduled_command_execution`, shown on `/command-scheduler/history/{id}` (link in the list) and by the new `scheduler:history` command; the latest `keep` entries per command are kept (see README)
- New option `register_migrations`: the bundle ships Doctrine migrations (portable schema API) that create its tables or complete those of older versions, the history table only with `execution_history` (see README)
- New read-only JSON API v2 (`/command-scheduler/api/v2/...`): commands, executions, monitor (503), console commands, cron translation; snake_case, ISO 8601 dates, RFC 9457 problem details. It replaces API v1
- API v2: commands have an `invalid_schedule` field (`next_execution` is `null` for disabled, running and invalid commands alike)
- API v2: the cron translation falls back from a region without its own translation to the language (`lang=pt_BR` returned 422, now `pt`); `lang` in the response is the language of the description
- New command `scheduler:enable [name] [--all]`, the counterpart of `scheduler:disable` (like it, it can't be scheduled)

#### Changes

- New `RetryPolicy`: the one place that decides whether and when a failed run is retried; `ScheduledCommandLocker::release()` and `ExecutionResult::willBeRetried()` each had their own copy of that rule
- List UI: the tooltip of the cron expression is shown in the language of the user again (#168); `cron_translate` falls back from the region (`pt_BR`) to the language, then to English
- List UI: the unlock / disable confirm dialogs show the confirmation question instead of the button label; enabling a command no longer asks to "disable" it
- `scheduler:monitor --dump` shows the mail subject built from `monitor_mail_subject`
- New `ScheduledCommandLocker` and `Schedule\LockTimeout`: locking at execution start, unlocking at the end and manual unlocking (`scheduler:unlock`, GUI) in one place, one lock timeout rule for `scheduler:monitor`, `/command-scheduler/monitor` and `scheduler:unlock`
- `scheduler:add` validates like the GUI (it stored empty names, invalid cron expressions, unknown, excluded and dangerous commands) and reports the violations; new `ScheduledCommandManager::create()` / `update()` validate, store and dispatch `SchedulerCommandCreatedEvent`, which was never dispatched before
- New constraint `AllowedCommand` on `BaseScheduledCommand::$command`: the command must exist and be allowed by the excluded/included/dangerous commands configuration on every write path (GUI, `scheduler:add`, EasyAdmin, own code)
- `CommandSchedulerExecution` gets the log path instead of the parameter bag and builds its console application on first use
- `scheduler:execute` runs the scheduled commands in `%kernel.environment%` instead of falling back to `test` when `--env` is unavailable, always releases its lock (also after an exception) and no longer special-cases the test output
- `scheduler:start`: stops gracefully on SIGTERM / SIGINT (`scheduler:stop` no longer kills a running command), new options `--time-limit`, `--memory-limit`, `--max-runs`, closes the database connection between runs, stops within a second instead of up to a minute (see UPGRADE)
- `scheduler:start`: a failing `scheduler:execute` run (e.g. the database is unreachable) is logged and no longer stops the scheduler; an entity manager closed by a run is reset, so the following runs work again
- `scheduler:monitor` and the monitor endpoint report enabled commands with an invalid schedule (they would never run)
- The monitor notification (mail, chat), the `SchedulerCommandFailedEvent` message, `scheduler:monitor --dump` and the API v2 monitor say why a command is reported: failed, lock timed out or invalid schedule (new `MonitorReason`); no more `locked: 1` / empty booleans
- GUI: no inline scripts, event handlers or style attributes, works with a Content-Security-Policy without `'unsafe-inline'` (`js/list.js`, `js/confirm.js` with `data-confirm`), see UPGRADE
- `scheduler:monitor` and the monitor endpoints report locks older than one day also without `lock_timeout`: a command left locked by a crash never runs again and went unnoticed (see UPGRADE)

#### Security

- List actions (toggle, remove, execute, unlock) are POST-only and CSRF-protected; requires `symfony/security-csrf` (see UPGRADE)
- Fix open redirect via the `referer` parameter of the execute/unlock actions
- Fix path traversal in `logFile` (anchored validation + basename at execution)
- Console command details API respects excluded/included namespaces
- `process_isolation`: the arguments of a scheduled command can no longer change the environment of its process (`--env`, `-e`, `--`)
- Ping back URLs are also redacted in the log if the HTTP client normalized them, and in the list page and its CSV export (new Twig filter `redact_url`)
- `scheduler:execute` refuses commands outside `excluded_commands` / `excluded_command_namespaces` / `included_command_namespaces` (also when abbreviated), see UPGRADE
- Validate the `lang` parameter of `/command-scheduler/api/trans_cron_expression` (path traversal / file inclusion in the cron translator)
- The `referer` redirect of the execute/unlock actions is relative and no longer uses the Host header
- Block ping back requests to private networks (SSRF); opt-in via `ping_back_allow_private_network: true`
- The monitor endpoint only returns the number of failed commands; the list of failed commands is opt-in via `monitor_endpoint_details: true` and never contains arguments and log files (BC break, see UPGRADE)
- Commands with direct database / secrets / file system access or that destroy data (`doctrine:query:sql`, `doctrine:schema:drop`, `doctrine:schema:update`, `doctrine:migrations:migrate`, `error:dump`, `session:clear`, `secrets:*`, `make:*`, ...) and `scheduler:start` / `scheduler:stop` are excluded by default; opt-in via `allow_dangerous_commands: true`, see UPGRADE
- More commands are excluded by default: `translation:pull`, `dotenv:dump`, `importmap:require|remove|update`, `doctrine:migrations:diff|generate|dump-schema`, `server:dump` and the `scheduler:*` commands that manage other scheduled commands (`add`, `remove`, `delete`, `disable`, `unlock`, `execute`, `execute-immediately`), see UPGRADE
- Also excluded by default: `debug:container`, `debug:config`, `debug:dotenv` (print secrets), `mailer:test`, `assets:install`, `translation:extract`, `messenger:failed:remove`, `server:log`, `scheduler:sync`, see UPGRADE
- The GUI pages send `X-Frame-Options: SAMEORIGIN` and `Content-Security-Policy: frame-ancestors 'self'` (clickjacking)
- The GUI pages send a strict `Content-Security-Policy` (own host only, no inline scripts); new option `content_security_policy` (BC break for template overrides with inline scripts and assets on another host, see UPGRADE)
- Credentials in exception messages (DSNs, `token=...`, authorization headers) are masked in the log files, the execution history, the API and the failure notifications; the traces in the log files no longer contain arguments
- New log files and directories are not accessible for other users of the host (see UPGRADE)
- EasyAdmin template: the CSRF tokens (part of the URL) are only valid for one action and command; disabled commands can't be executed. Copy the template again
- The create / edit form always requires a CSRF token, even if form CSRF protection is disabled globally
- The PID file of `scheduler:start` / `scheduler:stop` moved from the shared temp directory to `%kernel.project_dir%/var/command-scheduler.pid` (option `pid_file`), is created exclusively and symlinks / foreign files are refused (BC break, see UPGRADE)
- Ping back URLs (which usually contain a secret token) are redacted in log entries, including HTTP client error messages
- Default `log_path` is `%kernel.logs_dir%/command-scheduler` (created on demand), so a scheduled command can't write into the application log (BC break, see UPGRADE)
- Neutralize spreadsheet formulas in the CSV export of the list (CSV injection)
- New option `access_role`, default `ROLE_ADMIN`: the bundle checks the role itself on every page and API endpoint except the monitor endpoint, in addition to the `access_control` rules of the application; `null` turns it off (BC break, see UPGRADE)
- Requires `twig/twig` ^3.32.1 (security fixes: `autoescape` was ignored inside macros and `embed`)

#### Fixes

- `scheduler:execute` of different applications (or environments) on the same server no longer block each other: the lock was shared by the whole host, it now belongs to the application (see UPGRADE)
- Edit form: use the Bootstrap 5 form theme, so every field is styled (the ping back URLs and notes had no styling, the check boxes were misaligned) and validation errors are shown next to their field; the left card is titled "Settings"; Cancel and Save on one line; `float-end` instead of the Bootstrap 4 `float-right` on the list page
- Return 404 instead of 500 for unknown scheduled command ids in list actions
- Unknown ids larger than the INTEGER column (e.g. `/command-scheduler/detail/edit/2147483648`) return 404 instead of a database error on PostgreSQL
- The migrations of the bundle are not transactional on MySQL (implicit commit of DDL, deprecated by doctrine/migrations)
- `/command-scheduler/monitor` returning 200 when exactly one command failed or is locked
- Without `lock_timeout` (default `false`) `/command-scheduler/monitor` reported every running (locked) command as timed out; `false` became a timeout of 0 seconds. `lock_timeout` is now validated (`false` or a positive number of seconds)
- `scheduler:unlock` ignored the configured `lock_timeout` and always used one hour unless `--lock-timeout` was given
- Wrong argument order (http client / notifier) when wiring `SchedulerCommandSubscriber`
- A command locked by another process (e.g. a scheduler on another host) was executed anyway and then unlocked; it is now skipped (`CommandSchedulerExecution::RESULT_LOCKED`)
- An unknown command or invalid arguments crashed `scheduler:execute` and left the command locked forever; they now fail with return code -1
- A scheduled command closing the entity manager broke the scheduler; the manager is now reset
- The query service ignored the `doctrine_manager` option and always used the default entity manager
- The bundle entity was always mapped on the default entity manager instead of the one configured with `doctrine_manager`; now covered by an integration test with two entity managers
- `scheduler:stop` no longer sends a signal when the PID file is empty or invalid
- Monitoring notification crashed for commands that never ran
- A scheduled command that never ran was never executed by `scheduler:execute` (unless "execute immediately" was set); its schedule now starts at its creation, see UPGRADE
- The next execution shown in the list, `/command-scheduler/api/list`, `scheduler:list` and `scheduler:monitor` now matches what `scheduler:execute` does (new `Schedule\CronSchedule`): overdue commands show "now" instead of the next cron match after now
- The list, `/command-scheduler/api/list`, `scheduler:list` and `scheduler:remove` completion were only sorted (enabled first, then priority) with the bundle's repository; custom entities are sorted the same way now
- The create form of the GUI only checked the unique name: the cron expression, log file name, ping back URLs and tags of new commands were not validated (`validation_groups` `['new']` replaced the default group)
- An empty `log_path` became `/` (log files in the file system root); `log_path: false` / `null` / `''` disable the log files
- A command edited (GUI, CLI) while it was running stayed locked forever if the run failed (`OptimisticLockException` when unlocking it)
- A cron expression that never matches (e.g. `0 0 30 2 *`) was accepted and then stopped `scheduler:execute` before any command ran; it is rejected by the validation, skipped by the scheduler, and the list page, `/api/list`, `scheduler:list` and `scheduler:monitor` show "invalid schedule" instead of failing (also for invalid expressions stored without validation)
- `/command-scheduler/detail/edit/{id}` with an unknown id showed an empty form, saving created a new command; it returns 404
- `scheduler:execute` ran a command that was disabled (GUI, CLI) while the commands before it were running, and ran a command a second time if another scheduler (e.g. on another host) had run it meanwhile; the current row is checked when the command is locked, such commands are skipped (new `ExecutionStatus::Skipped`, `ScheduledCommandLocker::tryAcquire()`), see UPGRADE
- The name of an existing command could be changed with a crafted request (the field was only `readonly` in the HTML); it is disabled, a submitted name is ignored
- A `%` in `monitor_mail_subject` other than the two `%s` placeholders (e.g. `Cron 100%`) made `scheduler:monitor` fail with a `ValueError` and no notification was sent
- A stale PID file (crash, `kill -9`, reboot, container restart) whose PID belonged to another process by now blocked `scheduler:start` ("already running"), and `scheduler:stop` sent that process `SIGINT`; the running scheduler holds a lock on its PID file, a file without lock is stale and replaced / removed without a signal
- Saving the edit form overwrote changes made while it was open (e.g. re-enabled a command that was just disabled); the form detects changes of the edited values and refuses to save (an execution meanwhile is no conflict)
- "Execute" in the list on a disabled command set a flag that ran it as soon as it was enabled; it is refused (and not shown). "Execute immediately" requested while the command runs is no longer lost: the flag is reset when a run starts, not when it ends
- The monitor reported a running command whose previous run failed as "lock timed out" (mail, chat, `--dump`, API v2); the monitor records why it reports each command (`MonitorReport::reasonOf()`, `SchedulerCommandFailedEvent::getReason()`)
- The runtime in the post-execution log was only the seconds part (a run of 2 minutes 5 seconds was logged as "05 seconds"); it is the total in seconds (new `ExecutionProfile::getDuration()` / `SchedulerCommandPostExecutionEvent::getDuration()`)

#### Documentation

- The README explains how to exempt only `/command-scheduler/monitor` from the admin access rule
- Rewrite the EasyAdmin integration (CSRF-protected execute/unlock/toggle actions, drop EasyAdmin 2 YAML)
- EasyAdmin template: POST-only actions (`renderAsForm()` + `#[AdminRoute]`, required for custom actions with pretty URLs since EasyAdmin 4.29), `MenuItem::linkTo()`, fix server error when saving with empty notes / required fields; now covered by an integration test against EasyAdmin 4.29
- EasyAdmin template: migrate to EasyAdmin 5 (`FormField::addFieldset()`, `@extends AbstractCrudController<ScheduledCommand>`); the integration test now runs against EasyAdmin 5.10

#### Development

- `SECURITY.md`: how to report a vulnerability; a weekly `composer audit` in CI; Dependabot also updates the Composer constraints; `bin/update-vendor-assets.php` refuses a download that doesn't match the recorded SHA-256
- `composer depcheck` (shipmonk/composer-dependency-analyser, run in CI): composer.json lists exactly the packages the code uses. Removed the unused `symfony/lock`, `symfony/finder`, `symfony/yaml` (now dev dependencies of the tests) and `symfony/property-access`; added the packages the code used without requiring them (`symfony/http-foundation`, `symfony/event-dispatcher`, `symfony/options-resolver`, `symfony/string`, `symfony/doctrine-bridge`, `symfony/translation-contracts`, `symfony/polyfill-php86` (`\SortDirection` on PHP 8.5), `psr/log`, `psr/event-dispatcher`, `ext-filter`)
- Mutation testing with Infection (`composer mutation`, CI: Mutation_Testing): `Service/` and `Schedule/`, about 80% covered-code MSI, the build fails below 78%. Tests that let mutants escape were fixed (a cron expression that never matches without an anchor, the rollback of a skipped lock, `release()` not retrying by default, the order-dependent `RemoveCommandTest::testComplete`). The test databases, caches and logs moved to `Tests/App/TestPaths::buildDir()` (one directory per Infection process), and the test kernels log to a file instead of stderr
- Remove the unused `Resources/config/validation.php` (never loaded; constraints are attributes on `BaseScheduledCommand`)
- CI runs the tests against MySQL 8.4 and PostgreSQL 17 as well (`TEST_DATABASE_URL`)
- Remove unused constructor dependencies, stricter types (phpstan level 6: 42 → 1 finding)
- CI also tests the lowest dependency versions allowed by composer.json; the tests fail on deprecations, notices and warnings; the upcoming Symfony version is really tested (it ran PHPUnit 9 and ignored the result); `symfony/phpunit-bridge` removed
- Phpstan (level max, with phpstan-phpunit) also checks the tests, the fixtures, `Resources/config` (was excluded by mistake) and the documented integrations; `LoadScheduledCommandData` no longer swallows errors

### New in Version 6:
- Read Upgrade
- Add extensible entity architecture: extend `BaseScheduledCommand` to add custom fields (see README)
- Ensure that the log file reside in the log directory and finish with a ".log" extension
- Add command `scheduler:disable` to disable one or all scheduled commands
- Add support of Symfony 7, 8
- Drop support of Symfony < 7.4
- Drop support of php < 8.2
- Bump minimum dependencies
- rename branch `master` to `main`

### New in Version 5:
- Add command to disable commands (by name or all). Useful for staging environments
- Drop support of Symfony < 5.4

### New in Version 4:
- API for all functions (in development)
- Event-Handling (preExecution, postExecution). You can subscribe to this [Events](Resources/doc/integrations/events/index.md)
- Monitoring: Optional Notifications with the [Symfony Notifier](https://symfony.com/doc/current/notifier.html) Component. Default: E-Mail
- Refactored Execution of Commands to Services. You can use them now from other Services.
- Handled error in Command Parsing. So there is no 500 Error while parsing commands.
- You CLI-commands for add, remove and list scheduled commands
- Improved UI of command-execution in cli

### Version 3:
- An admin interface to add, edit, enable/disable or delete scheduled commands.
- For each command, you define :
    - name
    - symfony console command (choice based on native `list` command)
    - cron expression (see [Cron format](http://en.wikipedia.org/wiki/Cron#Format) for informations)
    - output file (for `$output->write`)
    - priority
- A new console command `scheduler:execute [--dump] [--no-output]` which will be the single entry point to all commands
- Management of queuing and prioritization between tasks
- Locking system, to stop scheduling a command that has returned an error
- Monitoring with timeout or failed commands (Json URL and command with mailing)
- Translated in french, english, german and spanish
- An [EasyAdmin](https://github.com/EasyCorp/EasyAdminBundle) configuration template available [here](Resources/doc/integrations/easyadmin/index.md)
- **Beta** - Handle commands with a daemon (unix only) if you don't want to use a cronjob
