# Operations Runbook

## Core commands
- Migrate: `php bin/migrate.php`
- Worker: `php bin/worker.php`
- Scheduler: `php bin/scheduler.php`
- Cleanup: `php bin/cleanup.php`
- Schedules: `php bin/schedule.php list|pause|resume|delete`
- Notifications: `php bin/notification.php list|rotate-secret|delete`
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
- Failed logins: `SELECT ip_address, COUNT(*) FROM audit_logs WHERE action='auth.login.failed' GROUP BY ip_address ORDER BY 2 DESC LIMIT 20;`
- Webhook delivery health: `SELECT success, COUNT(*) FROM webhook_deliveries GROUP BY success;`

## Incident checklist
1. Confirm database writeability (`data/*.sqlite`).
2. Confirm worker process is running.
3. Verify Moz credentials in `.env`.
4. Inspect `storage/logs/app.log` with correlation IDs.
5. Requeue dead jobs manually if root cause fixed.
6. If updater apply failed, inspect updater state from dashboard or `php bin/updater.php status` and verify git working tree is clean. Reasons such as `release_tag_moved` or `release_changed_since_confirmation` mean that the release is not the one that was confirmed: compare it on GitHub before the next check.

## Retention
`php bin/cleanup.php` uses the days that an administrator saved on the dashboard (1 to 3650). Until then, `RETENTION_DAYS` from `.env` counts (90).

| Data | Deleted |
| --- | --- |
| Audit log, telemetry, webhook deliveries, schedule runs, finished and dead jobs | after the retention time |
| Export files | after the retention time; an unchanged scan reuses its file for one hour |
| Updater backups | after the retention time, or when there are more than five; the newest one always stays |
| Rate limit counters | after one day |
| Cached Moz answers | when they expire |
| Projects, scans and results, queued and running jobs | never |

## Restore a backup by hand
Only needed if the updater reports `rollback_error=database_restore_failed`. The log entry `updater.apply.failed` has the `backup_path`.
1. Stop the web server, worker and scheduler.
2. Copy `data/app.sqlite`, `data/app.sqlite-wal` and `data/app.sqlite-shm` to a safe place, then delete the two last ones.
3. `cp storage/updater/backups/<file>.bak data/app.sqlite`, with the owner and mode of the old file.
4. Check it with `php bin/user.php list`, then start everything.
