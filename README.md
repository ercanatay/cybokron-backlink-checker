# Cybokron Backlink Checker

Cybokron Backlink Checker is a modular PHP platform for backlink auditing at team scale. It includes asynchronous scans, RBAC, API access, scheduling, alerts, export pipelines, and 10-language localization (including Turkish).

Version 2.2.3 is a security release. The web interface from 2.2.0 stays the same: every page follows the system light or dark theme, adapts to phones and tablets, supports right-to-left Arabic, and works without JavaScript.

## Latest Release (v2.2.3 - 2026-12-28)

This release ends the old webhook signature, which could not stop repeated requests, and adds checks around deployment and updates. **If you use webhooks, read the upgrade notes before the update.**

### Security

- **Webhooks**: requests carry only `X-Backlink-Signature-V2`, which covers time and delivery id. The old `X-Backlink-Signature` covers only the body, so a recorded request stayed valid forever. It is sent only with `WEBHOOK_LEGACY_SIGNATURE=true`.
- **Nginx**: the example configuration no longer serves hidden files such as `public/.htaccess`, and text files get the `nosniff` header too.

### Fixes

- **Translations**: 62 texts in nine languages. In most of them, "Last apply" of the updater read like "last application". Others had wrong grammar, were still English, or used two words for one thing. On narrow phones, the German status of a waiting scan no longer covers the number beside it.

### Deployment and Tests

- A complete Nginx example with HTTPS, and a table that compares it with the `.htaccess` files: [Deployment](docs/DEPLOYMENT.md#nginx). CI checks both examples with `nginx -t`.
- Dependabot looks for new versions of the pinned actions, the Docker images and Composer packages every week.
- A new test updates a real clone of the project: check, confirmation on the dashboard, worker, backup, migrations, and the way back after a broken release.

### Upgrade Notes

- **Webhook receivers** that check `X-Backlink-Signature` refuse every request after the update. Change them to `X-Backlink-Signature-V2` first; [API](docs/API.md#webhook-deliveries) has an example. Versions from 2.2.2 on send it already.
- **More time needed?** Add `WEBHOOK_LEGACY_SIGNATURE=true` to `.env` **before** the update. Older versions ignore this line. Remove it when all receivers are changed.
- **New secret**: afterwards, `php bin/notification.php rotate-secret <id>` gives a webhook a new secret, and requests recorded with the old one become worthless.
- **Nginx**: compare your configuration with `docs/nginx/`. If you use Docker, run `docker compose up --build -d` and `docker compose restart web`.
- **Worker**: restart it after the update. There is no new migration.
- The regression suite (`php tests/run.php`, 228 tests) passes on PHP 8.4.

All details: [Security](docs/SECURITY.md#upgrade-notes-for-version-223).

## Screenshots

All screenshots use demo data.

| Login | Dashboard |
| --- | --- |
| ![Login page](docs/screenshots/login.png) | ![Dashboard with projects and latest scans](docs/screenshots/dashboard.png) |
| Sign in to the workspace | Projects, roles, and latest scans |

| Project | Scan results |
| --- | --- |
| ![Project page with scan form and scan history](docs/screenshots/project.png) | ![Scan details with summary, trend, and results](docs/screenshots/scan.png) |
| Queue scans, review history and schedules | Summary, trend, filters, exports, and results |

### Dark Theme

![Scan details in the dark theme](docs/screenshots/scan-dark.png)

The dark theme follows the system setting.

### Mobile

| Dashboard | Scan results |
| :---: | :---: |
| <img src="docs/screenshots/mobile-dashboard.png" alt="Dashboard on a phone" width="260"> | <img src="docs/screenshots/mobile-scan.png" alt="Scan details on a phone" width="260"> |

## Previous Release (v2.2.2 - 2026-12-28)

This release closes the remaining points of the security review and fixes problems from a test in three browsers. All installations should update. Read the upgrade notes first.

### Security

- **Reverse proxy and host names**: `X-Forwarded-*` headers count only from `TRUSTED_PROXIES`, `APP_ALLOWED_HOSTS` can refuse other host names, and the HTTPS redirect uses the host of `APP_URL`. Responses over HTTPS carry HSTS.
- **Webhooks**: every new webhook has a secret of its own. `X-Backlink-Signature-V2` covers time and delivery id, so receivers can refuse repeated requests.
- **Content Security Policy**: `'unsafe-inline'` is gone, for scripts and styles.
- **Login**: failed attempts are also limited per account, from all addresses together.
- **Roles**: only editors and administrators create projects and test webhooks.
- **Less to find out**: scans of other projects look like missing ones, and adding a member gives the same answer with and without an account.
- **Audit log**: also covers failed logins, exceeded limits, settings, members, notifications, schedules, exports, API writes, command line tools and updates.
- **Data**: the cleanup uses the days that were saved on the dashboard and also deletes old exports and backups. Database, logs, exports and backups are closed to other accounts of the server.
- **Updater**: the database backup is complete and checked, and nothing is changed without it. A rollback restores code and database while the site is in use.
- **Document root**: an `.htaccess` in the project folder keeps `.env`, data and code closed if Apache does not point to `public/`.
- **CI**: actions are pinned to commits, and a new job builds and starts the Docker image, which runs as `www-data`.

### Fixes

- In Arabic, the external link icon in the scan results no longer covers the domain in Firefox and WebKit.
- `HEAD` requests get the same status and headers as `GET` instead of 404.
- An unchanged scan is exported once per hour and format instead of on every click.

### Upgrade Notes

- **Retention**: look at the days on the dashboard before the next `php bin/cleanup.php`. The value is used now, and old exports and backups are deleted too.
- **HTTPS**: set `APP_URL` to the public address if `SECURITY_FORCE_HTTPS` is on. Set `SECURITY_HSTS_SECONDS=0` before the update if the site may go back to HTTP.
- **Proxy**: `APP_TRUST_PROXY_HEADERS` now has an effect. List the proxy in `TRUSTED_PROXIES`.
- **Webhooks**: existing ones keep working. `php bin/notification.php list` shows those that still use `WEBHOOK_SIGNING_SECRET`; `php bin/notification.php rotate-secret <id>` gives them their own.
- **Roles**: accounts without the global role `editor` or `admin` cannot create projects any more. [Security](docs/SECURITY.md#roles-of-an-account) shows how to add a role.
- **Worker**: restart it after the update. There is no new migration.
- `APP_KEY` is not used by any version and can be deleted from `.env`.
- The regression suite (`php tests/run.php`, 222 tests) passes on PHP 8.4.

All details: [Security](docs/SECURITY.md#upgrade-notes-for-version-222).

## Previous Release (v2.2.1 - 2026-12-27)

This release closes weaknesses in sign-in, outbound requests, permissions, exports and the updater. All installations should update. Some behavior changes, so read the upgrade notes first.

### Security

- **Login limit**: a trailing slash (`/login/`) no longer avoids the limit for login attempts.
- **Outbound requests (SSRF)**: scans, redirects, Slack and webhooks connect only to addresses that were checked before, for IPv4 and IPv6. Ports are limited to 80 and 443 by default, and large responses are cut off.
- **Webhook test**: `POST /api/v1/webhooks/test` no longer returns the response body of the target.
- **Default secrets**: the example administrator password is refused, for the first start and for sign-in. Webhooks are not signed with an empty or published secret.
- **Viewer role**: viewers only read, on the web and in the API, and see only the host of notification addresses.
- **Accounts and tokens**: account state and roles are read from the database on every request. API tokens and project members can be revoked, and a new password ends all sessions and tokens of the account.
- **Updater**: installs exactly the release commit that was confirmed, never the tip of the branch.
- **Exports**: CSV and TXT cells that look like a formula stay text.
- **Error output**: PHP messages no longer reach the response, where they could also remove the Content Security Policy and other security headers.
- **Docker and CI**: images contain no `.env` or data, containers do not run as root, the port is only open on the local computer, and the CI workflow has read access only.

### Fixes

- One broken schedule no longer stops the schedules after it. New schedules are checked when they are added, and a schedule is paused after five failures in a row.
- Scans have a time limit, and each project has a limit for unfinished scans. Jobs of a stopped worker are taken back.
- A scan that is cancelled during its last target stays cancelled.
- Processes that start at the same time no longer apply a migration twice.

### Upgrade Notes

- **API clients**: `POST /api/v1/auth/login` now needs `scopes`. New tokens expire after 90 days (`API_TOKEN_TTL_DAYS`); existing tokens keep their old lifetime.
- **New endpoints**: `POST /auth/logout`, `GET /tokens`, `POST /tokens/{tokenId}/revoke` and `POST /projects/{projectId}/members/remove`, all below `/api/v1`.
- **Viewers** get `403` when they start or cancel a scan or add a schedule.
- **Updater**: choose "Check now" before the next "Apply update". Without a check by this version, nothing is installed.
- **Database and worker**: migration `002_session_version.sql` runs by itself. Restart the worker after the update.
- **Suggested `.env` settings**: a random `WEBHOOK_SIGNING_SECRET`, `COOKIE_SECURE=true` if the site uses HTTPS, and `OUTBOUND_ALLOWED_PORTS` if scans or webhooks use other ports than 80 and 443.
- **Docker**: run `docker compose up --build -d` and change the owner of existing volumes once, as described in [Deployment](docs/DEPLOYMENT.md).
- The regression suite (`php tests/run.php`, 178 tests) passes on PHP 8.4.

All details: [Security](docs/SECURITY.md).

## Previous Release (v2.2.0 - 2026-12-27)

### Highlights

- Redesigned web interface for every page: light and dark theme from the system setting, phone and tablet layouts, right-to-left Arabic, and self-hosted fonts. All pages work without JavaScript.
- Cancelling a scan and applying an update ask for confirmation first. Active result filters appear as removable links.
- Web errors are shown as an error page in the user's language, and web messages are translated into all 10 locales. API responses are unchanged.
- Login and guest error pages follow `Accept-Language`, then `APP_DEFAULT_LOCALE`.

### Fixes

- Fixed two access checks: a saved view needs access to its project, and an export can only be downloaded by members of its project.
- Fixed settings from `.env.example` that never reached the app (`MOZ_ACCESS_ID`, `MOZ_SECRET_KEY`, `SLACK_WEBHOOK_URL`, `SMTP_FROM`).
- Real environment variables now take precedence over `.env`; the test suite no longer touches the development database.
- CSV/TXT exports are RFC 4180 compliant and free of PHP 8.4 deprecations.
- Improved detection of `none` robots directives, repeated `X-Robots-Tag` headers, comma-separated `rel` values, and redirects.
- Webhook retries report the real attempt number and failure reason.

### Upgrade Notes

- The document root must be `public/`, because styles and fonts are served from `public/assets/`.
- Added `public/.htaccess` for Apache deployments.
- The regression suite (`php tests/run.php`, 123 tests) passes on PHP 8.4.

## Previous Release (v2.1.7 - 2026-02-12)

- Renamed product branding to **Cybokron Backlink Checker** across defaults, localization catalogs, architecture docs, and notification subjects.
- Updated updater test fixtures to the renamed GitHub repository: `https://github.com/ercanatay/cybokron-backlink-checker`.
- Aligned package metadata and default crawler user-agent with the new brand identity.

### Release Snapshot (2026-02-12)

- This is a branding and repository-rename release; core scan/updater behavior is unchanged.

## Highlights

- Modular architecture with clear domain/service/controller separation
- Legacy-compatible `/index.php` entrypoint shim
- SQLite persistence with versioned migrations
- Queue-based scan execution with retries and dead-letter behavior
- Team RBAC (`admin`, `editor`, `viewer`)
- CSRF protection, hardened sessions, API token scopes, rate limiting
- Moz provider adapter with cache TTL and health metadata
- Backlink extraction with robust URL normalization and host-equivalent matching
- Robots noindex detection from meta and `X-Robots-Tag`
- Multi-link capture per result and link relation classification
- Historical trend comparison against previous completed scan
- Saved result views and advanced filtering/sorting
- Scheduled scans using supported RRULE patterns
- Alert channels: Email, Slack, signed webhook
- Webhook delivery logging and retry via worker queue
- Export formats: CSV, TSV/TXT, XLSX, JSON
- Opt-in telemetry and configurable retention cleanup
- i18n catalogs with fallback and RTL support for Arabic
- Balanced CI quality gates with lint + automated tests

## Professional Feature Matrix (40)

1. Modular app architecture
2. Composer autoloading (PSR-4)
3. `.env` configuration
4. Startup configuration validation
5. Local authentication
6. Team RBAC
7. CSRF enforcement
8. Scoped API tokens
9. Login/API rate limiting
10. Security headers + cookie hardening
11. Structured error payloads
12. Structured JSON logging + correlation IDs
13. Audit logs
14. SQLite migrations
15. Legacy compatibility shim
16. Background queue
17. Retry/backoff + dead jobs
18. Concurrency chunk controls
19. URL normalization (IDN-aware)
20. Host-equivalent backlink matching
21. Robots directive analysis
22. Absolute URL resolution
23. Link type classification (`dofollow/nofollow/ugc/sponsored`)
24. Multi-link capture
25. Redirect chain + final status capture
26. Moz-first provider abstraction
27. Provider cache TTL
28. Scan trend reporting
29. Advanced result filtering/sorting + saved views
30. CSV/TSV/XLSX/JSON exports
31. Team project/workspace model
32. Recurring schedules
33. Email/Slack/webhook alerts
34. Webhook delivery logs
35. REST API v1
36. Telemetry opt-in
37. Retention cleanup policy
38. 10-language localization + fallback
39. Arabic RTL support
40. Accessibility and keyboard-first UX affordances

## Supported Locales

- `en-US` (default)
- `tr-TR`
- `es-ES`
- `fr-FR`
- `de-DE`
- `it-IT`
- `pt-BR`
- `nl-NL`
- `ru-RU`
- `ar-SA` (RTL)

Catalog format: `resources/lang/{locale}.json` with `_meta` (`version`, `lastReviewed`, `rtl`).

## Tech Stack

- PHP 8.2+
- SQLite (PDO)
- cURL + DOM + intl
- Optional Docker (Nginx + PHP-FPM + worker + scheduler)

## Repository Layout

```text
bootstrap/             # app bootstrap + autoload fallback
src/
  Controllers/         # WebController, ApiController
  Database/            # PDO wrapper + Migrator
  Domain/              # enums + URL/link domain logic
  Http/                # request/response/router/session/rate limiter
  I18n/                # translator + locale detection
  Providers/           # metrics provider adapters (Moz)
  Security/            # CSRF/token/password services
  Services/            # scan queue/export/schedule/notification logic
templates/             # server-rendered UI (shared parts in partials/)
resources/lang/        # 10 locale catalogs
migrations/            # SQL schema
bin/                   # operational CLI commands
docs/                  # deep technical docs
public/index.php       # web root entrypoint
public/assets/         # stylesheet and self-hosted fonts
index.php              # legacy compatibility shim
```

## Quick Start (Local)

Needs PHP 8.2+ with the extensions `pdo_sqlite`, `curl`, `dom`, `intl` and `zip`.

1. Copy environment file:

```bash
cp .env.example .env
```

2. Edit `.env`:
- `BOOTSTRAP_ADMIN_EMAIL`
- `BOOTSTRAP_ADMIN_PASSWORD` (required, at least 12 characters)
- `MOZ_ACCESS_ID`
- `MOZ_SECRET_KEY`
- Slack settings if used

3. Run migrations:

```bash
php bin/migrate.php
```

4. Start local web server:

```bash
php -S 127.0.0.1:8080 -t public
```

5. Open:

- `http://127.0.0.1:8080/`

6. Start background processes (separate terminals):

```bash
php bin/worker.php
php bin/scheduler.php
```

## Docker Deployment

```bash
cp .env.example .env
# configure .env

docker compose up --build -d
```

Application URL: `http://localhost:8080`, only on this computer. The code comes from the image, so run the command again after an update. Details: `/docs/DEPLOYMENT.md`.

Services:
- `web` (Nginx)
- `app` (PHP-FPM)
- `worker` (queue consumer)
- `scheduler` (recurring scan trigger)

## Shared Hosting Deployment

1. Upload all files.
2. Point document root to `public/`. Nginx ignores `.htaccess`: with the project folder as document root, it publishes `.env` and the database. See `/docs/DEPLOYMENT.md`.
3. Ensure PHP 8.2+ with extensions: `pdo_sqlite`, `curl`, `dom`, `intl`, `zip` (for XLSX exports).
4. Create `.env` from `.env.example`.
5. Run `php bin/migrate.php` once.
6. Add cron jobs:

```cron
* * * * * php /path/to/bin/scheduler.php
* * * * * php /path/to/bin/worker.php 20
0 3 * * * php /path/to/bin/cleanup.php
```

## Authentication and RBAC

- Bootstraps first admin from `.env` if no users exist. Without a password of your own, the application does not start.
- Accounts, passwords and tokens are managed with `php bin/user.php`.
- Roles:
  - `admin`: full control
  - `editor`: scan + schedule + notification management, new projects
  - `viewer`: read-only project/scan access
- The same roles exist for every project. Whoever creates a project is its `admin` and manages its members.

## API v1

Base: `/api/v1`

- `POST /auth/login`, `POST /auth/logout`
- `GET /tokens`, `POST /tokens/{tokenId}/revoke`
- `POST /projects`
- `POST /projects/{projectId}/members/remove`
- `POST /scans`
- `GET /scans/{scanId}`
- `GET /scans/{scanId}/results`
- `POST /scans/{scanId}/cancel`
- `POST /schedules`
- `GET /exports/{exportId}`
- `POST /webhooks/test`

See full details in `/docs/API.md`.

## Queue, Scheduler, and Retention

- Scan creation enqueues `scan.run` jobs.
- Worker processes scans, webhook delivery, and updater jobs (`updater.check`, `updater.apply`).
- Scheduler creates scans from due schedule rules and enqueues hourly updater checks.
- Cleanup task purges old operational data based on retention.

Commands:

```bash
php bin/worker.php
php bin/scheduler.php
php bin/cleanup.php
php bin/schedule.php list
php bin/notification.php list
php bin/user.php list
php bin/updater.php status
php bin/updater.php check
php bin/updater.php apply
```

## Automatic Updater

- Release source: GitHub stable releases/tags (pre-release and draft are ignored).
- Apply mode: admin-triggered update apply; periodic checks are automatic.
- Apply pipeline: verify the release commit -> `git merge --ff-only <commit>` -> `php bin/migrate.php` -> `composer install` only when `composer.lock` changes.
- Safety controls:
  - updater lock file (`storage/updater/update.lock`)
  - dirty repository guard (apply is blocked)
  - only the confirmed release commit is installed, never the tip of the branch
  - optional check of signed tags (`UPDATER_REQUIRE_SIGNED_TAGS`)
  - checked SQLite backup before apply (`storage/updater/backups`); without one, nothing is changed
  - rollback to previous commit on failure, and of the database if a migration has changed it
- Dashboard controls:
  - `POST /settings/updater/check`
  - `POST /settings/updater/apply`

## Exports

Per-scan exports are generated on demand and persisted in `storage/exports`:

- CSV
- TSV/TXT
- XLSX
- JSON

## Security Defaults

- Session hardening (`HttpOnly`, `SameSite`, secure cookie on HTTPS); accounts and roles are checked on every request
- CSRF tokens for state-changing forms
- API scopes, expiry and revocation + token hashing (`sha256`)
- Outbound requests only to checked public addresses (SSRF protection)
- Rate limiting in SQLite for login/API paths, and per account
- Strict security headers, CSP without inline code, HSTS on HTTPS
- Audit logging for sensitive actions

See `/docs/SECURITY.md`.

## Observability

- JSON logs: `storage/logs/app.log`
- Correlation ID included in response headers and log contexts
- Optional telemetry (`TELEMETRY_ENABLED` or settings toggle)

## Testing and CI

Run locally:

```bash
php tools/lint.php
php tests/run.php
```

CI pipeline:
- `.github/workflows/ci.yml`
- Lint + automated tests + Docker build on push/pull request

## Key Environment Variables

Variables already defined in the process environment take precedence over `.env`.

- `APP_ENV`, `APP_DEBUG`, `APP_URL`
- `DB_PATH`
- `SESSION_*`, `COOKIE_*`, `SECURITY_FORCE_HTTPS`, `SECURITY_HSTS_SECONDS`
- `APP_TRUST_PROXY_HEADERS`, `TRUSTED_PROXIES`, `APP_ALLOWED_HOSTS`
- `RATE_LIMIT_LOGIN_PER_15_MIN`, `RATE_LIMIT_LOGIN_ACCOUNT_PER_15_MIN`, `RATE_LIMIT_API_PER_MIN`
- `MOZ_ACCESS_ID`, `MOZ_SECRET_KEY`, `MOZ_API_ENDPOINT`
- `SCAN_*`, `QUEUE_*`, `OUTBOUND_ALLOWED_PORTS`
- `API_TOKEN_TTL_DAYS`, `UPDATER_REQUIRE_SIGNED_TAGS`
- `RETENTION_DAYS` (until a value is saved on the dashboard)
- `WEBHOOK_SIGNING_SECRET` (deprecated, only for older webhooks without a secret), `WEBHOOK_LEGACY_SIGNATURE` (only until all receivers check version 2), `SLACK_WEBHOOK_URL`, `SMTP_FROM`
- `TELEMETRY_ENABLED`
- `BOOTSTRAP_ADMIN_*`

## Migration from Legacy Script

- `/index.php` remains available and now boots the modular app.
- Results are persisted in SQLite instead of session-only storage.
- Scans run asynchronously through queue workers.
- UI and API now require authenticated access.

See `/docs/MIGRATION.md`.

## Troubleshooting

### Login fails for bootstrap admin
- "Setup is not complete": run `php bin/migrate.php`; it says what is missing in `.env`.
- `BOOTSTRAP_ADMIN_*` only counts for the first start. Later, use `php bin/user.php passwd <email>`.
- Ensure database is writable (`data/`).

### Scans stay queued
- Worker is not running. Start `php bin/worker.php`.

### Scheduled scans do not trigger
- Scheduler is not running. Start `php bin/scheduler.php` or cron equivalent.
- The schedule is paused after repeated failures: `php bin/schedule.php list`, then `resume <id>`.

### Moz DA/PA missing
- Check `MOZ_ACCESS_ID` and `MOZ_SECRET_KEY`.
- Inspect `storage/logs/app.log` for upstream errors.

### Export download missing
- Ensure `storage/exports` is writable.

## Support / Sponsorship

I’m Ercan Atay, a software engineer building practical, open-source tools that help people work faster and smarter. My focus is on web technologies, automation, and developer productivity.

Your sponsorship helps me maintain and improve projects like Backlink Checker, add new features, fix issues quickly, and keep everything accessible to the community.

If my work saves you time or supports your business, your support will directly fuel more reliable releases, better documentation, and long-term open-source sustainability. Thank you for being part of this journey.

- GitHub Sponsors: `https://github.com/sponsors/ercanatay`
- Buy Me a Coffee: `https://buymeacoffee.com/ercanatay`

## License

MIT. See `LICENSE`.
