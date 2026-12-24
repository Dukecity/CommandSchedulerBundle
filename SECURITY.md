# Security Policy

## Supported versions

| Version | Security fixes |
|---------|----------------|
| 7.x     | yes            |
| 6.x     | yes            |
| < 6.0   | no             |

## Reporting a vulnerability

Please don't open a public issue or pull request.

Report it privately on GitHub:
[Report a vulnerability](https://github.com/Dukecity/CommandSchedulerBundle/security/advisories/new)
(repository → "Security" → "Report a vulnerability").

Helpful details:

- the version of the bundle, PHP and Symfony
- the relevant part of the `dukecity_command_scheduler` configuration (without secrets)
- the steps to reproduce it, and what an attacker gains
- the access an attacker needs (none, a logged-in user, a user with the `access_role`)

We discuss the report and the fix with you in the private advisory and publish it with the fixed release.

## Scope

Users with the `access_role` (default `ROLE_ADMIN`) may schedule every console command that the configuration allows.
That is the purpose of the bundle, not a vulnerability. Ways around the restrictions are: running excluded commands,
access without the role, reading or writing files through the log file name, ping backs to blocked networks, and similar.
