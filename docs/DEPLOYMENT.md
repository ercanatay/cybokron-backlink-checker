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

- For other visitors, put a proxy with HTTPS in front of port 8080 and use these settings. The containers see the proxy with an address of the Docker network, so that network must be trusted:

  ```env
  APP_URL=https://links.example.com
  APP_ALLOWED_HOSTS=links.example.com
  COOKIE_SECURE=true
  APP_TRUST_PROXY_HEADERS=true
  TRUSTED_PROXIES=172.16.0.0/12
  ```

  `docker network inspect` shows the real network. Port 8080 must stay closed for others, because everyone who reaches it directly can then choose an address.
- Volumes from version 2.2.0 or older belong to root. The login page then still opens, but every login fails with status 400, and `docker compose exec app php bin/cleanup.php` reports `attempt to write a readonly database`. Change the owner once, while the containers are stopped:

  ```bash
  docker compose stop
  docker compose build
  docker compose run --rm --user root app chown -R www-data:www-data data storage
  docker compose up -d
  ```

  New volumes belong to `www-data` from the start.
- The updater needs a git working tree and does not work in the containers.

## Option B: Shared hosting
1. Upload repository files.
2. Point document root to `public/`. On Apache, `public/.htaccess` provides the front controller (requires `mod_rewrite` and `AllowOverride All`). If the document root cannot be changed, the `.htaccess` in the project folder sends every request to `public/`; without `mod_rewrite` it closes the folder. Nginx and other servers ignore these files: there, a document root other than `public/` publishes `.env` and the database. Test it with `curl -I https://<host>/.env`, which must not answer 200.
3. Ensure PHP 8.2+ with extensions: `pdo_sqlite`, `curl`, `dom`, `intl`, `zip` (for XLSX exports).
4. Copy `.env.example` to `.env`, configure secrets. `BOOTSTRAP_ADMIN_PASSWORD` is required for the first start.
5. Run migrations once: `php bin/migrate.php`.
6. Configure cron:
   - `* * * * * php /path/to/bin/scheduler.php`
   - `* * * * * php /path/to/bin/worker.php 20`
   - `0 3 * * * php /path/to/bin/cleanup.php`

## Reverse proxy
Behind a proxy, set `APP_TRUST_PROXY_HEADERS=true` and list its addresses in `TRUSTED_PROXIES`. The proxy must set `X-Forwarded-Proto` and add the visitor to `X-Forwarded-For`. Details: [SECURITY.md](SECURITY.md#reverse-proxy-and-host-names).

## File permissions
The application creates its data with the modes `0700` and `0600`. If the web server and the worker run as different accounts, put them into one group and prepare the folders once:
```bash
chgrp -R <group> data storage
chmod -R u=rwX,g=rwX,o= data storage
find data storage -type d -exec chmod g+s {} +
```
New files are still created for their owner only, so one account for both is simpler and recommended.

## Updater requirements
- Deployment path must be a valid git working tree with `origin` configured.
- `worker` and `scheduler` processes must run continuously for automatic updater checks.
- Updater apply is admin-triggered from dashboard or `php bin/updater.php apply`. It installs the release that the last check found, so run a check first.
- On successful apply, restart application background processes (worker/scheduler) to load latest code.
