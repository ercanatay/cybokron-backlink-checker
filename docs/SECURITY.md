# Security

## Upgrade notes for the version after 2.2.0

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

## Updater

The updater compares three things before it changes a file: the release commit of the last check, the commit that was confirmed on the dashboard, and the commit of the tag on GitHub. `UPDATER_REQUIRE_SIGNED_TAGS=true` also runs `git verify-tag`; it needs signed release tags and the public key on the server. Whoever can publish a release can still run code on the server, so protect the repository with branch and tag rules.
