### New in Version 7:

- `createdAt` and `lastExecution` are `DateTimeImmutable` (mutable Doctrine `datetime` type is deprecated), see UPGRADE
- Security: list actions (toggle, remove, execute, unlock) are POST-only and CSRF-protected; requires `symfony/security-csrf` (see UPGRADE)
- Security: fix open redirect via the `referer` parameter of the execute/unlock actions
- Security: fix path traversal in `logFile` (anchored validation + basename at execution)
- Security: console command details API respects excluded/included namespaces
- Security: `scheduler:execute` refuses commands outside `excluded_commands` / `excluded_command_namespaces` / `included_command_namespaces` (also when abbreviated), see UPGRADE
- Security: validate the `lang` parameter of `/command-scheduler/api/trans_cron_expression` (path traversal / file inclusion in the cron translator)
- Security: the `referer` redirect of the execute/unlock actions is relative and no longer uses the Host header
- Return 404 instead of 500 for unknown scheduled command ids in list actions
- Fix `/command-scheduler/monitor` returning 200 when exactly one command failed or is locked
- Fix: without `lock_timeout` (default `false`) `/command-scheduler/monitor` reported every running (locked) command as timed out; `false` became a timeout of 0 seconds. `lock_timeout` is now validated (`false` or a positive number of seconds)
- Fix: `scheduler:unlock` ignored the configured `lock_timeout` and always used one hour unless `--lock-timeout` was given
- Security: block ping back requests to private networks (SSRF); opt-in via `ping_back_allow_private_network: true`
- Security: `/command-scheduler/monitor` only returns the number of failed commands (`{"FAILED": n}`); the list of failed commands is opt-in via `monitor_endpoint_details: true` and never contains `ARGUMENTS` and `LOGFILE` (BC break, see UPGRADE)
- Security: commands with direct database / secrets / file system access or that destroy data (`doctrine:query:sql`, `doctrine:schema:drop`, `doctrine:schema:update`, `doctrine:migrations:migrate`, `error:dump`, `session:clear`, `secrets:*`, `make:*`, ...) and `scheduler:start` / `scheduler:stop` are excluded by default; opt-in via `allow_dangerous_commands: true`, see UPGRADE
- Security: more commands are excluded by default: `translation:pull`, `dotenv:dump`, `importmap:require|remove|update`, `doctrine:migrations:diff|generate|dump-schema`, `server:dump` and the `scheduler:*` commands that manage other scheduled commands (`add`, `remove`, `delete`, `disable`, `unlock`, `execute`, `execute-immediately`), see UPGRADE
- Add option `included_commands`: allow list of single commands (adds up with `included_command_namespaces`)
- Docs: the README explains how to exempt only `/command-scheduler/monitor` from the admin access rule
- Security: the GUI pages send `X-Frame-Options: SAMEORIGIN` and `Content-Security-Policy: frame-ancestors 'self'` (clickjacking)
- Security: the create / edit form always requires a CSRF token, even if form CSRF protection is disabled globally
- Security: the PID file of `scheduler:start` / `scheduler:stop` moved from the shared temp directory to `%kernel.project_dir%/var/command-scheduler.pid` (option `pid_file`), is created exclusively and symlinks / foreign files are refused (BC break, see UPGRADE)
- Security: ping back URLs (which usually contain a secret token) are redacted in log entries, including HTTP client error messages
- Security: default `log_path` is `%kernel.logs_dir%/command-scheduler` (created on demand), so a scheduled command can't write into the application log (BC break, see UPGRADE)
- Security: neutralize spreadsheet formulas in the CSV export of the list (CSV injection)
- Fix wrong argument order (http client / notifier) when wiring `SchedulerCommandSubscriber`
- Docs: rewrite the EasyAdmin integration (CSRF-protected execute/unlock/toggle actions, drop EasyAdmin 2 YAML)
- EasyAdmin template: POST-only actions (`renderAsForm()` + `#[AdminRoute]`, required for custom actions with pretty URLs since EasyAdmin 4.29), `MenuItem::linkTo()`, fix server error when saving with empty notes / required fields; now covered by an integration test against EasyAdmin 4.29
- EasyAdmin template: migrate to EasyAdmin 5 (`FormField::addFieldset()`, `@extends AbstractCrudController<ScheduledCommand>`); the integration test now runs against EasyAdmin 5.10
- Remove the unused `Resources/config/validation.php` (never loaded; constraints are attributes on `BaseScheduledCommand`)
- List UI: the unlock / disable confirm dialogs show the confirmation question instead of the button label; enabling a command no longer asks to "disable" it
- Fix: a command locked by another process (e.g. a scheduler on another host) was executed anyway and then unlocked; it is now skipped (`CommandSchedulerExecution::RESULT_LOCKED`)
- Fix: an unknown command or invalid arguments crashed `scheduler:execute` and left the command locked forever; they now fail with return code -1
- Fix: a scheduled command closing the entity manager broke the scheduler; the manager is now reset
- Fix: the query service ignored the `doctrine_manager` option and always used the default entity manager
- Fix: the bundle entity was always mapped on the default entity manager instead of the one configured with `doctrine_manager`; now covered by an integration test with two entity managers
- Fix: `scheduler:stop` no longer sends a signal when the PID file is empty or invalid
- Implement option `send_ok`: `scheduler:monitor` also notifies if no command failed (new `SchedulerCommandMonitorOkEvent`)
- `scheduler:monitor --dump` shows the mail subject built from `monitor_mail_subject`
- Fix: monitoring notification crashed for commands that never ran
- Code quality: remove unused constructor dependencies, stricter types (phpstan level 6: 42 → 1 finding)
- Add option `excluded_commands` to hide single commands in the UI and API (combinable with the namespace options)
- Add tags: label scheduled commands in the edit form (comma separated), shown as a searchable column with a tag filter in the list, as `TAGS` in `/command-scheduler/api/list` and `/command-scheduler/monitor`, as a column of `scheduler:list` and in the EasyAdmin template (new nullable JSON column `tags`, see UPGRADE)
- Add command `scheduler:execute-immediately` to force one, multiple or all scheduled commands to run on the next `scheduler:execute`
- Fix: a scheduled command that never ran was never executed by `scheduler:execute` (unless "execute immediately" was set); its schedule now starts at its creation, see UPGRADE
- Fix: the next execution shown in the list, `/command-scheduler/api/list`, `scheduler:list` and `scheduler:monitor` now matches what `scheduler:execute` does (new `Schedule\CronSchedule`): overdue commands show "now" instead of the next cron match after now
- New `ScheduledCommandStore`: the only service reading and writing scheduled commands (configured entity class and entity manager); commands and controllers use it instead of their own repository lookups. `ScheduledCommandQueryService` is deprecated (it extends the store)
- New `ScheduledCommandLocker` and `Schedule\LockTimeout`: locking at execution start, unlocking at the end and manual unlocking (`scheduler:unlock`, GUI) in one place, one lock timeout rule for `scheduler:monitor`, `/command-scheduler/monitor` and `scheduler:unlock`
- Fix: the list, `/command-scheduler/api/list`, `scheduler:list` and `scheduler:remove` completion were only sorted (enabled first, then priority) with the bundle's repository; custom entities are sorted the same way now
- Fix: the create form of the GUI only checked the unique name: the cron expression, log file name, ping back URLs and tags of new commands were not validated (`validation_groups` `['new']` replaced the default group)
- `scheduler:add` validates like the GUI (it stored empty names, invalid cron expressions, unknown, excluded and dangerous commands) and reports the violations; new `ScheduledCommandManager::create()` / `update()` validate, store and dispatch `SchedulerCommandCreatedEvent`, which was never dispatched before
- New constraint `AllowedCommand` on `BaseScheduledCommand::$command`: the command must exist and be allowed by the excluded/included/dangerous commands configuration on every write path (GUI, `scheduler:add`, EasyAdmin, own code)
- New `CommandPolicy`: the immutable allow / deny rules, used by the GUI, the API, the constraint and `scheduler:execute`. `CommandParser` lists and describes the allowed commands; its setters were removed, so the configuration can't be relaxed at runtime (BC break, see UPGRADE)
- New `CommandSchedulerExecution::execute()` returns an `ExecutionResult` (status: succeeded, failed, locked, not allowed, command not found, error; exit code; exception), also available in `SchedulerCommandPostExecutionEvent::getExecutionResult()`; `scheduler:execute` reports why a command did not run. `executeCommand()` (int return code) is deprecated
- Controllers use constructor injection instead of setters (BC break, see UPGRADE)
- Split `SchedulerCommandSubscriber` into `SchedulerCommandSubscriber` (logging), `PingBackSubscriber` and `MonitorNotificationSubscriber`; ping back requests time out after 10 seconds; the unused option `ping_back_provider` is deprecated (BC break, see UPGRADE)
- Remove `ScheduledCommandMappingPass`: the bundle entity mapping is only registered without a custom `scheduled_command_class` (`DoctrineOrmMappingsPass` enabled parameter)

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
