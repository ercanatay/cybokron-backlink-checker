# Testing Strategy

Run all checks:
```bash
php tools/lint.php
php tests/run.php
```

Test coverage buckets:
- Unit: URL normalization, link classification, page analysis (rel, robots, redirects), locale fallback, `.env` loading, export formats.
- Integration: rendered pages (login, dashboard, project, scan, errors) with roles and empty states, web messages in the user locale, `HEAD` requests, queue lifecycle, retention and file modes, updater backup and rollback, RRULE schedule handling, guest locale, email/Slack/webhook delivery (stubbed transport).
- Security: CSRF validity, rate limiting behavior, access to saved views and exports, admin-only updater, SSRF guard and pinned connections, role matrix for web and API, account state, token lifecycle, malformed input, bootstrap password, trusted proxies and host names, HSTS, Content Security Policy, login limit per account, audit log, document root, Docker and workflow files.
- Localization: 10-locale key and placeholder parity + RTL marker.
- API: endpoint contract presence + error payload shape.
- E2E smoke: entrypoint compatibility.
- Performance guardrail: 500-URL run limit enforcement.

`tests/Support/TestServer.php` starts PHP's built-in server for tests that need real HTTP responses. The updater is tested with temporary git repositories.

Page tests run each request in its own PHP process through `tests/Support/isolated_request.php`.

The suite is isolated from a local `.env`: it uses temporary databases and blank Moz/Slack credentials.

`run_request.php` records response headers through `record_headers.php`, because PHP drops them on the command line.

CI pipeline: `.github/workflows/ci.yml`. A second job checks `docker-compose.yml`, builds the image and starts it.
