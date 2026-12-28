# Security

## Upgrade notes for version 2.2.3

Before the update, look at the receivers of your webhooks:
- The header `X-Backlink-Signature` is no longer sent. A receiver that checks it refuses every request after the update. Change it to `X-Backlink-Signature-V2`, which version 2.2.2 sends already. See [Webhook signatures](#webhook-signatures).
- If a receiver cannot be changed in time, add `WEBHOOK_LEGACY_SIGNATURE=true` to `.env` before the update. Older versions ignore this line.
- A receiver that checks no signature at all is not affected, but accepts requests from everyone.

If you use Nginx, compare your configuration with [nginx/https.conf](nginx/https.conf). The old example served `public/.htaccess`; the file has no secret.

There is no new migration. Restart the worker after the update.

## Upgrade notes for version 2.2.2

An existing installation starts without any change to `.env`. Before the update, check these points:
- **`SECURITY_FORCE_HTTPS=true`**: the redirect now goes to the host of `APP_URL`, no longer to the `Host` header. Set `APP_URL` to the public address.
- **`APP_TRUST_PROXY_HEADERS=true`** had no effect before. Now it is used, for proxies in `TRUSTED_PROXIES` only. See [Reverse proxy](#reverse-proxy-and-host-names).
- **Roles**: only accounts with the global role `admin` or `editor` create projects. An account without a role counts as a viewer. The first account of an installation is an `admin`. See [Roles of an account](#roles-of-an-account).
- **Integrations** that read `403` from `/api/v1/scans/{scanId}` for foreign scans now get `404`.

What behaves differently:
- **HSTS**: responses over HTTPS carry `Strict-Transport-Security` for a year. Browsers then refuse plain HTTP for this host. Set `SECURITY_HSTS_SECONDS=0` first if the site may go back to HTTP.
- **New webhooks** get a random secret that is shown once, or need one with at least 16 characters. Existing ones keep working. See [Webhook signatures](#webhook-signatures).
- **`POST /api/v1/webhooks/test`** needs the project role `editor` or `admin`, and is never signed with `WEBHOOK_SIGNING_SECRET`.
- **Members**: the form gives the same answer with and without an account, and accepts 30 changes per user and hour.
- **Login**: at most 30 failed attempts per account in 15 minutes from all addresses together (`RATE_LIMIT_LOGIN_ACCOUNT_PER_15_MIN`).
- **Retention**: the days that were saved on the dashboard are now really used. Look at the value before the next `php bin/cleanup.php`: it also deletes old exports and updater backups.
- **File modes**: database, logs, exports and backups are only readable by their owner, or by the group if it may already write. If the web server and the worker are different accounts, put both into one group and use the modes `0770` and `0660`.
- **Content Security Policy**: `'unsafe-inline'` is gone. Changed templates cannot use `style` attributes or inline scripts.
- **Document root**: the project folder now has an `.htaccess` that serves `public/` only. Another document root than `public/` is still not recommended.
- **`HEAD`** requests are answered like `GET`, without the body. Before, they got 404.
- **`X-Correlation-Id`** from a caller is used only if it has up to 64 letters, digits, dots, dashes or underscores.

There is no new migration. Restart the worker after the update.

## Upgrade notes for version 2.2.1

Before the update:
- An existing installation starts without any change to `.env`. If an account still uses the password from the old `.env.example`, it can no longer sign in. Set a new one with `php bin/user.php passwd <email>`.
- If scans or webhooks use ports other than 80 and 443, list all ports in `OUTBOUND_ALLOWED_PORTS`.
- If `WEBHOOK_SIGNING_SECRET` is empty or still `change_webhook_secret`, webhooks without a secret of their own are sent **without** `X-Backlink-Signature`. Set a random value (`openssl rand -hex 32`) and give it to the receivers.

What behaves differently:
- **Viewers** only read. They can no longer cancel scans or add schedules, on the web and in the API (403), and they see only the host of notification addresses.
- **API login** needs `scopes` with known names (422 otherwise). New tokens expire after `API_TOKEN_TTL_DAYS` (90). Existing tokens keep working as they were created; look at them with `php bin/user.php tokens <email>`.
- **`POST /api/v1/webhooks/test`** returns only `success` and `status_code`.
- **Sessions** end `SESSION_TTL_MINUTES` after the login, and at once when the account is deactivated or its password changes. Changed roles apply to the next request.
- **Schedules** are checked when they are added (time zone, rule, root domain, 1 to 500 targets). A schedule that fails five times in a row is paused; see `php bin/schedule.php`.
- **Scans** stop after `SCAN_MAX_DURATION_SECONDS` and keep their results. A project can have `SCAN_MAX_ACTIVE_PER_PROJECT` queued or running scans.
- **Updater**: "Apply update" installs the commit of the release that the last check found. Without a check, nothing is installed; run "Check now" once after this update.
- **CSV and TXT exports** put an apostrophe before text that a spreadsheet would run as a formula. XLSX and JSON are unchanged.
- **Docker**: the containers use the code of the image instead of the project folder, run as `www-data`, and the port is only open on this computer. See [DEPLOYMENT.md](DEPLOYMENT.md).
- `APP_KEY` was never used and is gone from `.env.example`.

Migration `002_session_version.sql` runs by itself. Restart the worker after the update.

## Reverse proxy and host names

Everyone can send `X-Forwarded-For` and `X-Forwarded-Proto`. They count only if `APP_TRUST_PROXY_HEADERS=true` and the connection comes from an address in `TRUSTED_PROXIES` (addresses or CIDR blocks, default `127.0.0.1,::1`). Without this, all visitors behind a proxy share the login limit, and the application does not know about HTTPS.

- The proxy must add to or replace `X-Forwarded-For`, and set `X-Forwarded-Proto`.
- From the right, the first address that is no trusted proxy is the visitor.
- `APP_ALLOWED_HOSTS` lists the accepted host names, separated by commas. The host of `APP_URL` is always accepted. Other names get `400`. If the setting is empty, every name is accepted.

## Webhook signatures

Every webhook has a secret of its own, so one project cannot pass its messages on as those of another one. `X-Backlink-Signature-V2` covers time, delivery id and body, which lets the receiver refuse repeated requests; [API.md](API.md#webhook-deliveries) shows how.

The old header `X-Backlink-Signature` covers only the body: whoever has recorded one request can send it again at any time, and a receiver that checks only this header accepts it. It is no longer sent. `WEBHOOK_LEGACY_SIGNATURE=true` in `.env` sends it next to version 2 again, for all webhooks, until the receivers are changed. A receiver must never fall back to it when version 2 is missing.

To move an existing webhook:
1. `php bin/notification.php list` shows how each webhook is signed.
2. Change the receiver so that it checks `X-Backlink-Signature-V2`, the time in it, and the delivery id.
3. `php bin/notification.php rotate-secret <id>` prints a new secret. Give it to the receiver at once: the next delivery uses it. Requests that someone recorded with the old signature are then worthless, once the receiver has dropped the old secret.
4. When all receivers are changed, remove `WEBHOOK_LEGACY_SIGNATURE` from `.env` and restart the worker.

`WEBHOOK_SIGNING_SECRET` is deprecated. It only signs webhooks from older versions that were saved without a secret.

## Outbound requests

Scans, redirects, Slack and webhooks share one HTTP client. Before every request and every redirect, it
1. accepts only `http` and `https` on `OUTBOUND_ALLOWED_PORTS`,
2. resolves all A and AAAA records and refuses the host if one of them is private, local or reserved,
3. connects only to the addresses it has checked, so a second DNS answer has no effect.

Proxy settings from the environment are ignored. A server that can only reach the internet through a proxy cannot scan.

## Accounts and tokens

| Task | Command |
| --- | --- |
| List accounts | `php bin/user.php list` |
| New password, ends all sessions and tokens | `php bin/user.php passwd <email>` |
| Stop all access of an account | `php bin/user.php deactivate <email>` |
| End all sessions and tokens | `php bin/user.php revoke-all <email>` |
| Show or revoke API tokens | `php bin/user.php tokens <email>`, `php bin/user.php revoke-token <email> <id>` |

The password is read from the terminal or STDIN, never from the arguments. Project admins remove members on the project page.

### Roles of an account

There is no command for global roles yet. This statement for `data/app.sqlite` lets an account create projects:

```sql
INSERT OR IGNORE INTO user_roles(user_id, role_id, created_at)
SELECT u.id, r.id, datetime('now') FROM users u, roles r WHERE u.email = 'editor@example.com' AND r.name = 'editor';
```

It counts from the next request. `php bin/user.php list` shows the roles.

### Login limits

Failed logins are limited per address (`RATE_LIMIT_LOGIN_PER_15_MIN`) and per account. Someone who uses up the limit of an account blocks its logins for up to 15 minutes, except from addresses that signed in to it in the last 30 days.

## Audit log

The table `audit_logs` has one row for every login, failed login and exceeded limit, for every change to projects, members, notifications, schedules, scans, tokens, settings and exports, on the web, in the API and with the command line tools, and for the result of every update. A row has the account, address, browser and correlation id. It never has passwords, tokens, secrets, the typed e-mail address of a failed login or the path of a webhook address. The rows are deleted after the retention time.

```sql
SELECT created_at, user_id, action, target_type, target_id, ip_address, metadata_json FROM audit_logs ORDER BY id DESC LIMIT 50;
```

## Updater

The updater compares three things before it changes a file: the release commit of the last check, the commit that was confirmed on the dashboard, and the commit of the tag on GitHub. `UPDATER_REQUIRE_SIGNED_TAGS=true` also runs `git verify-tag`; it needs signed release tags and the public key on the server. Whoever can publish a release can still run code on the server, so protect the repository with branch and tag rules.

The scheduler only looks for releases. An update starts after an administrator has confirmed it on the dashboard, or with `php bin/updater.php apply` on the server; there is no command for cron that installs updates by itself.

Before the first change, the updater makes a checked copy of the database; without it, the update does not start. If a later step fails, the code goes back to the old commit. The database goes back too if a migration has already changed it; data from the minutes in between is then lost.

## Accepted risks

| Risk | Why it stays | What limits it |
| --- | --- | --- |
| Release tags are not signed, and `UPDATER_REQUIRE_SIGNED_TAGS` is off by default | There is no signing key for the releases yet. With the check on, no installation could update. | HTTPS to GitHub, the confirmed commit, the comparison with the tag on GitHub, and an administrator who starts the update. On GitHub, a ruleset forbids everyone to move or delete `v*` tags, and another one forbids to delete `main` or to rewrite its history. A stolen GitHub account could still publish a new release, so protect it with two-factor login. |
| Updates are not installed automatically | An update can change behavior, and only a person can decide when that is fine. | The dashboard shows a new release within the check interval. Watch the releases on GitHub. |
| Someone can block the login of an account for up to 15 minutes by using up its limit | Without a limit per account, many addresses together could try passwords. | Addresses that signed in to the account in the last 30 days are not blocked, and every failed attempt is in the audit log. |
| `WEBHOOK_LEGACY_SIGNATURE=true` allows repeated requests again | Receivers need time to change. | It is off by default. The secret can be changed per webhook at any time. |
| `server.log` is part of the git history (commit `49058c4`) | The file has seven lines of the PHP development server: start time, local ports, connections. It has no secret, address or path of a user. Rewriting the history would break every clone and the updater. | The file was deleted, and `*.log` files stay out of images. |
| Project admins can find out whether an account exists | The member list has to show who was added. | The form gives the same answer for all addresses, is limited to 30 per hour, and every attempt is in the audit log. |
| Exports are created by a `GET` request | Links to exports keep working. The file is the same as before while the scan does not change. | Only members can do it, and exports are deleted after the retention time. |
| Scans and results are never deleted by the cleanup | They are the product, not operational data. | Delete a project's rows in the database if the data must go. |
