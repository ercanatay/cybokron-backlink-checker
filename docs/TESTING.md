# Testing Strategy

Run all checks:
```bash
php tools/lint.php
php tests/run.php
```

Test coverage buckets:
- Unit: URL normalization, link classification, page analysis (rel, robots, redirects), locale fallback, `.env` loading, export formats.
- Integration: queue lifecycle, RRULE schedule handling, guest locale, email/Slack/webhook delivery (stubbed transport).
- Security: CSRF validity, rate limiting behavior.
- Localization: 10-locale key and placeholder parity + RTL marker.
- API: endpoint contract presence + error payload shape.
- E2E smoke: entrypoint compatibility.
- Performance guardrail: 500-URL run limit enforcement.

The suite is isolated from a local `.env`: it uses temporary databases and blank Moz/Slack credentials.

CI pipeline: `.github/workflows/ci.yml`
