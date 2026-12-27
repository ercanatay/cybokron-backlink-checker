# Deployment

## Option A: Docker (recommended)
```bash
cp .env.example .env
# edit .env values

docker compose up --build -d
```

Services:
- `web` (Nginx on `127.0.0.1:8080`)
- `app` (PHP-FPM)
- `worker` (queue consumer)
- `scheduler` (recurring schedule trigger + periodic updater check enqueue)

The code, without `.env` and data, is part of the image: run `docker compose up --build -d` after every update. The containers run as `www-data`, and only the volumes `app_data` and `app_storage` are writable.

- For other visitors, put a proxy with HTTPS in front of port 8080 and set `COOKIE_SECURE=true`.
- Volumes from version 2.2.0 or older belong to root. Change the owner once, before the start: `docker compose run --rm --user root app chown -R www-data:www-data data storage`.
- The updater needs a git working tree and does not work in the containers.

## Option B: Shared hosting
1. Upload repository files.
2. Point document root to `public/`. On Apache, `public/.htaccess` provides the front controller (requires `mod_rewrite` and `AllowOverride All`). With any other document root the pages load without styles, because `/assets/` is served from `public/assets/`.
3. Ensure PHP 8.2+ with extensions: `pdo_sqlite`, `curl`, `dom`, `intl`.
4. Copy `.env.example` to `.env`, configure secrets. `BOOTSTRAP_ADMIN_PASSWORD` is required for the first start.
5. Run migrations once: `php bin/migrate.php`.
6. Configure cron:
   - `* * * * * php /path/to/bin/scheduler.php`
   - `* * * * * php /path/to/bin/worker.php 20`
   - `0 3 * * * php /path/to/bin/cleanup.php`

## Updater requirements
- Deployment path must be a valid git working tree with `origin` configured.
- `worker` and `scheduler` processes must run continuously for automatic updater checks.
- Updater apply is admin-triggered from dashboard or `php bin/updater.php apply`. It installs the release that the last check found, so run a check first.
- On successful apply, restart application background processes (worker/scheduler) to load latest code.
