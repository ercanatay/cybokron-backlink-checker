# Operations Runbook

## Core commands
- Migrate: `php bin/migrate.php`
- Worker: `php bin/worker.php`
- Scheduler: `php bin/scheduler.php`
- Cleanup: `php bin/cleanup.php`
- Schedules: `php bin/schedule.php list|pause|resume|delete`
- Accounts and tokens: `php bin/user.php` (see [SECURITY.md](SECURITY.md))
- Updater status: `php bin/updater.php status`
- Updater check: `php bin/updater.php check`
- Updater apply: `php bin/updater.php apply`

## Monitoring points
- Queue depth: `SELECT status, COUNT(*) FROM jobs GROUP BY status;`
- Running scans: `SELECT * FROM scans WHERE status='running';` If a worker dies, the next worker takes its job back after `QUEUE_JOB_TIMEOUT_SECONDS`.
- Failed schedules: `SELECT * FROM schedule_runs WHERE status='failed' ORDER BY id DESC LIMIT 20;`
- Failed jobs: `SELECT * FROM jobs WHERE status='dead' ORDER BY id DESC LIMIT 50;`
- Updater job health: `SELECT id, type, status, attempts, last_error, created_at FROM jobs WHERE type IN ('updater.check', 'updater.apply') ORDER BY id DESC LIMIT 20;`
- Webhook delivery health: `SELECT success, COUNT(*) FROM webhook_deliveries GROUP BY success;`

## Incident checklist
1. Confirm database writeability (`data/*.sqlite`).
2. Confirm worker process is running.
3. Verify Moz credentials in `.env`.
4. Inspect `storage/logs/app.log` with correlation IDs.
5. Requeue dead jobs manually if root cause fixed.
6. If updater apply failed, inspect updater state from dashboard or `php bin/updater.php status` and verify git working tree is clean. Reasons such as `release_tag_moved` or `release_changed_since_confirmation` mean that the release is not the one that was confirmed: compare it on GitHub before the next check.

## Retention
Default retention is 90 days. Adjust via `.env` (`RETENTION_DAYS`) and UI settings.
