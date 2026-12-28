<?php

declare(strict_types=1);

namespace BacklinkChecker\Config;

final class Config
{
    /**
     * @param array<string, mixed> $items
     */
    public function __construct(private array $items)
    {
    }

    public static function build(string $rootPath): self
    {
        $defaults = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => 'http://localhost:8080',
            'APP_NAME' => 'Cybokron Backlink Checker',
            'APP_DEFAULT_LOCALE' => 'en-US',
            'APP_FALLBACK_LOCALE' => 'en-US',
            'APP_TIMEZONE' => 'UTC',
            'APP_TRUST_PROXY_HEADERS' => 'false',
            'TRUSTED_PROXIES' => '127.0.0.1,::1',
            'APP_ALLOWED_HOSTS' => '',
            'DB_PATH' => 'data/app.sqlite',
            'SECURITY_FORCE_HTTPS' => 'false',
            'SECURITY_HSTS_SECONDS' => '31536000',
            'SESSION_NAME' => 'backlink_pro_session',
            'API_TOKEN_TTL_DAYS' => '90',
            'SESSION_TTL_MINUTES' => '120',
            'COOKIE_SECURE' => 'false',
            'COOKIE_SAMESITE' => 'Lax',
            'RATE_LIMIT_LOGIN_PER_15_MIN' => '10',
            'RATE_LIMIT_LOGIN_ACCOUNT_PER_15_MIN' => '30',
            'RATE_LIMIT_API_PER_MIN' => '120',
            'MOZ_ACCESS_ID' => '',
            'MOZ_SECRET_KEY' => '',
            'MOZ_API_ENDPOINT' => 'https://lsapi.seomoz.com/v2/url_metrics',
            'MOZ_CACHE_TTL_SECONDS' => '21600',
            'SCAN_TIMEOUT_SECONDS' => '20',
            'SCAN_CONNECT_TIMEOUT_SECONDS' => '10',
            'SCAN_MAX_REDIRECTS' => '5',
            'SCAN_MAX_CONCURRENCY' => '5',
            'SCAN_MAX_RESPONSE_BYTES' => '5242880',
            'SCAN_MAX_DURATION_SECONDS' => '3600',
            'SCAN_MAX_ACTIVE_PER_PROJECT' => '10',
            'OUTBOUND_ALLOWED_PORTS' => '80,443',
            'SCAN_USER_AGENT' => 'CybokronBacklinkCheckerBot/2.0',
            'QUEUE_BATCH_SIZE' => '5',
            'QUEUE_SLEEP_SECONDS' => '2',
            'UPDATER_REQUIRE_SIGNED_TAGS' => 'false',
            'QUEUE_MAX_ATTEMPTS' => '3',
            'QUEUE_JOB_TIMEOUT_SECONDS' => '900',
            'RETENTION_DAYS' => '90',
            'TELEMETRY_ENABLED' => 'false',
            'WEBHOOK_SIGNING_SECRET' => '',
            'WEBHOOK_LEGACY_SIGNATURE' => 'false',
            'SLACK_WEBHOOK_URL' => '',
            'SMTP_FROM' => 'noreply@example.com',
            'BOOTSTRAP_ADMIN_EMAIL' => 'admin@example.com',
            'BOOTSTRAP_ADMIN_NAME' => 'Administrator',
            'BOOTSTRAP_ADMIN_PASSWORD' => '',
            'LOG_PATH' => 'storage/logs/app.log',
            'EXPORT_PATH' => 'storage/exports',
        ];

        $items = [];
        foreach ($defaults as $key => $default) {
            $items[$key] = $_ENV[$key] ?? $_SERVER[$key] ?? (getenv($key) !== false ? getenv($key) : null) ?? $default;
        }

        $items['ROOT_PATH'] = rtrim($rootPath, DIRECTORY_SEPARATOR);
        $items['DB_ABSOLUTE_PATH'] = self::makeAbsolutePath($items['ROOT_PATH'], (string) $items['DB_PATH']);
        $items['LOG_ABSOLUTE_PATH'] = self::makeAbsolutePath($items['ROOT_PATH'], (string) $items['LOG_PATH']);
        $items['EXPORT_ABSOLUTE_PATH'] = self::makeAbsolutePath($items['ROOT_PATH'], (string) $items['EXPORT_PATH']);

        return new self($items);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->items[$key] ?? $default;
    }

    public function string(string $key, string $default = ''): string
    {
        return (string) ($this->items[$key] ?? $default);
    }

    public function int(string $key, int $default = 0): int
    {
        return (int) ($this->items[$key] ?? $default);
    }

    public function bool(string $key, bool $default = false): bool
    {
        $raw = $this->items[$key] ?? $default;
        if (is_bool($raw)) {
            return $raw;
        }

        $value = strtolower((string) $raw);
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Entries of a comma-separated value.
     *
     * @return array<int, string>
     */
    public function list(string $key): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->string($key))), static fn (string $entry): bool => $entry !== ''));
    }

    private static function makeAbsolutePath(string $root, string $path): string
    {
        if ($path === '') {
            return $root;
        }

        if ($path[0] === '/' || preg_match('/^[A-Za-z]:\\\\/', $path) === 1) {
            return $path;
        }

        return $root . DIRECTORY_SEPARATOR . $path;
    }
}
