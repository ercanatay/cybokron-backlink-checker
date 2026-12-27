# SQLite Schema

Migration files: `migrations/001_init.sql`, `migrations/002_session_version.sql` (`users.session_version`, raised to end all sessions of a user)

## Identity and access
- `users`
- `roles`
- `user_roles`
- `api_tokens`

## Collaboration and projects
- `projects`
- `project_members`
- `notifications`
- `saved_views`

## Scan execution
- `scans`
- `scan_targets`
- `scan_results`
- `scan_links`
- `jobs`

## Integrations and operations
- `provider_cache`
- `exports`
- `schedules`
- `schedule_runs`
- `webhook_deliveries`
- `audit_logs`
- `settings`
- `telemetry_events`
- `rate_limits`
- `i18n_catalog_versions`
- `schema_migrations`

## Data lifecycle
- `bin/cleanup.php` deletes operational data after the retention time (90 days by default) and leaves projects, scans and results alone. See [OPERATIONS.md](OPERATIONS.md#retention).
- `settings` has the retention time under `retention.days`.
