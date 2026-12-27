# Architecture

Cybokron Backlink Checker is a modular PHP application using an SSR web UI plus REST API.

## Layers
- `src/App.php`: bootstrap, DI wiring, routing, middleware-like checks, security headers.
- `src/Controllers`: web and API boundary.
- `src/Services`: business workflows (auth, scans, queue, schedules, exports, alerts, retention, updater).
- `src/Providers`: external metric provider adapters (Moz-first).
- `src/Domain`: enums + URL/link domain rules.
- `src/Database`: PDO + migration engine.
- `resources/lang`: ICU-compatible locale catalogs.
- `templates`: SSR views. `templates/partials` holds the shared page parts (head, header, messages, dialogs, icons, scripts).
- `public/assets`: the only stylesheet (`bc.css`), font declarations and self-hosted fonts. There is no build step.

## Runtime components
- Web process (`index.php` or `public/index.php`)
- Queue worker (`bin/worker.php`)
- Scheduler loop (`bin/scheduler.php`)
- Retention task (`bin/cleanup.php`)
- Updater CLI (`bin/updater.php`)
- Administration CLI (`bin/user.php`, `bin/schedule.php`)

## Updater flow
- `scheduler.php` periodically enqueues `updater.check` jobs.
- `worker.php` executes `updater.check` and `updater.apply`.
- `UpdaterService` performs:
  - GitHub latest release lookup
  - release/tag validation (`stable semver` only)
  - comparison of the confirmed commit with the release tag on the remote
  - safe apply pipeline (`git merge --ff-only <commit>`, optional `composer install`, migration)
  - DB backup + rollback to previous commit on failure
  - updater state persistence in `settings` (`updater.config`, `updater.state`)

## Security posture
- Hardened session cookies (`HttpOnly`, `SameSite`, secure cookie on HTTPS); the account is read again on every request
- CSRF token enforcement on state-changing forms
- API bearer token scopes, expiry and revocation
- `src/Http/Authz.php`: project roles, shared by web and API
- `src/Services/HttpClient.php` + `src/Security/SsrfGuard.php`: the only way for scans and webhooks to reach other servers
- Basic request rate limiting in SQLite
- Structured JSON logs and correlation IDs
- CSP + security headers
