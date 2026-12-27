# Testing Strategy

Run all checks:
```bash
php tools/lint.php
php tests/run.php
```

Test coverage buckets:
- Unit: URL normalization, link classification, page analysis (rel, robots, redirects), locale fallback, `.env` loading, export formats.
- Integration: rendered pages (login, dashboard, project, scan, errors) with roles and empty states, web messages in the user locale, queue lifecycle, RRULE schedule handling, guest locale, email/Slack/webhook delivery (stubbed transport).
- Security: CSRF validity, rate limiting behavior, access to saved views and exports, admin-only updater, SSRF guard.
- Localization: 10-locale key and placeholder parity + RTL marker.
- API: endpoint contract presence + error payload shape.
- E2E smoke: entrypoint compatibility.
- Performance guardrail: 500-URL run limit enforcement.

Page tests run each request in its own PHP process through `tests/Support/isolated_request.php`.

The suite is isolated from a local `.env`: it uses temporary databases and blank Moz/Slack credentials.

CI pipeline: `.github/workflows/ci.yml`
