<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

use BacklinkChecker\Config\Config;

final class SessionManager
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param bool|null $isHttps How the visitor is connected; by default as PHP sees it, without a proxy
     */
    public function start(?bool $isHttps = null): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        // Otherwise PHP may clean up a session long before its time.
        ini_set('session.gc_maxlifetime', (string) max((int) ini_get('session.gc_maxlifetime'), $this->lifetime()));

        session_name($this->config->string('SESSION_NAME', 'backlink_pro_session'));
        session_set_cookie_params([
            'lifetime' => $this->lifetime(),
            'path' => '/',
            'domain' => '',
            'secure' => $this->config->bool('COOKIE_SECURE', false) || ($isHttps ?? Request::isHttps($_SERVER)),
            'httponly' => true,
            'samesite' => $this->config->string('COOKIE_SAMESITE', 'Lax'),
        ]);

        session_start();
    }

    /**
     * Replaces the stored user with the current account, or signs out. Without this, a deactivated account or a removed
     * role would keep working until the session ends.
     *
     * @param callable(int): ?array<string, mixed> $findUser Current account with its roles
     */
    public function refresh(callable $findUser): void
    {
        $stored = $this->user();
        if ($stored === null) {
            return;
        }

        $now = time();
        // Sessions from older versions have no start time; it begins with their first request.
        $_SESSION['signed_in_at'] ??= $now;
        $user = $findUser((int) ($stored['id'] ?? 0));

        if ($user === null
            || (int) $user['is_active'] !== 1
            || (int) $user['session_version'] !== (int) ($stored['session_version'] ?? 0)
            || $now - (int) $_SESSION['signed_in_at'] >= $this->lifetime()
        ) {
            $_SESSION = array_intersect_key($_SESSION, ['guest_locale' => true]);
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_regenerate_id(true);
            }
            return;
        }

        $_SESSION['user'] = $this->sessionUser($user);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function user(): ?array
    {
        $user = $_SESSION['user'] ?? null;

        return is_array($user) ? $user : null;
    }

    /**
     * Locale of the signed-in user, or the one detected for the guest session.
     */
    public function locale(): string
    {
        return (string) ($this->user()['locale'] ?? $_SESSION['guest_locale'] ?? 'en-US');
    }

    /**
     * @param array<string, mixed> $user
     */
    public function login(array $user): void
    {
        // Nothing from before the login is kept, above all not the CSRF token.
        $_SESSION = ['user' => $this->sessionUser($user), 'signed_in_at' => time()];
        session_regenerate_id(true);
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
        }
        session_destroy();
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function sessionUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'email' => (string) $user['email'],
            'display_name' => (string) $user['display_name'],
            'locale' => (string) ($user['locale'] ?? 'en-US'),
            'roles' => $user['roles'] ?? [],
            'session_version' => (int) ($user['session_version'] ?? 0),
        ];
    }

    private function lifetime(): int
    {
        return max(1, $this->config->int('SESSION_TTL_MINUTES', 120)) * 60;
    }
}
