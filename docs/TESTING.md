# Testing Strategy

Run all checks:
```bash
php tools/lint.php
php tests/run.php
```

Test coverage buckets:
- Unit: URL normalization, link classification, page analysis (rel, robots, redirects), locale fallback, `.env` loading, export formats.
- Integration: rendered pages (login, dashboard, project, scan, errors) with roles and empty states, web messages in the user locale, `HEAD` requests, queue lifecycle, retention and file modes, updater backup and rollback, RRULE schedule handling, guest locale, email/Slack/webhook delivery (stubbed transport).
- Security: CSRF validity, rate limiting behavior, access to saved views and exports, admin-only updater, SSRF guard and pinned connections, role matrix for web and API, account state, token lifecycle, malformed input, bootstrap password, trusted proxies and host names, HSTS, Content Security Policy, login limit per account, audit log, document root and Nginx examples, Docker, workflow and Dependabot files.
- Localization: 10-locale key and placeholder parity, known mistranslations + RTL marker.
- API: endpoint contract presence + error payload shape.
- E2E smoke: entrypoint compatibility.
- Performance guardrail: 500-URL run limit enforcement.

`tests/Support/TestServer.php` starts PHP's built-in server for tests that need real HTTP responses. The updater is tested with temporary git repositories: `UpdaterReleasePinTest` covers single steps, `UpdaterEndToEndTest` updates a clone of this project through the dashboard, the worker and the real migrations. Only the answers of GitHub are pretended, so nothing is fetched from the internet.

Page tests run each request in its own PHP process through `tests/Support/isolated_request.php`.

The suite is isolated from a local `.env`: it uses temporary databases and blank Moz/Slack credentials.

`run_request.php` records response headers through `record_headers.php`, because PHP drops them on the command line.

Not covered: a real screen reader such as VoiceOver (names, roles, headings and focus are only checked in the markup and by hand in the browser), Safari itself, and an update from the real GitHub.

CI pipeline: `.github/workflows/ci.yml`. A second job checks `docker-compose.yml`, runs `nginx -t` on both examples in `docs/nginx/`, builds the image and starts it.
