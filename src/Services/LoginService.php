<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Exceptions\LoginLimitException;
use BacklinkChecker\Http\RateLimiter;

/**
 * Checks e-mail address and password, the same way for the login form and the API.
 */
final class LoginService
{
    private const WINDOW_SECONDS = 900;

    /** An address with a login in this time still gets in when others have used up the limit of the account. */
    private const KNOWN_ADDRESS_DAYS = 30;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly AuthService $auth,
        private readonly AuditService $audit,
        private readonly RateLimiter $rateLimiter
    ) {
    }

    /**
     * The limit per address is checked before. This one is for attempts on one account from many addresses.
     *
     * @return array<string, mixed>|null The account with its roles
     * @throws LoginLimitException
     */
    public function attempt(string $email, string $password, string $ip): ?array
    {
        // Counted before the check, so attempts at the same time cannot slip through, and the same for unknown accounts.
        $key = 'login-account:' . hash('sha256', strtolower(trim($email)));
        $logLimit = fn () => $this->audit->log(null, 'rate_limit.exceeded', 'user', $this->accountId($email), ['limit' => 'login-account']);
        $isWithinLimit = $this->rateLimiter->hit($key, $this->config->int('RATE_LIMIT_LOGIN_ACCOUNT_PER_15_MIN', 30), self::WINDOW_SECONDS, $logLimit);
        if (!$isWithinLimit && !$this->isKnownAddress($email, $ip)) {
            throw new LoginLimitException('Too many login attempts');
        }

        $user = $this->auth->authenticate($email, $password);
        if ($user === null) {
            // The address may be a mistyped password, so only the id of a known account is written down.
            $this->audit->log(null, 'auth.login.failed', 'user', $this->accountId($email));

            return null;
        }
        $this->rateLimiter->takeBack($key);

        return $user;
    }

    private function accountId(string $email): ?string
    {
        $userId = $this->auth->userIdByEmail($email);

        return $userId === null ? null : (string) $userId;
    }

    private function isKnownAddress(string $email, string $ip): bool
    {
        return $this->db->fetchOne(
            "SELECT 1 FROM audit_logs WHERE user_id = ? AND ip_address = ? AND action IN ('auth.login', 'token.create') AND created_at >= ? LIMIT 1",
            [$this->auth->userIdByEmail($email), $ip, gmdate('c', time() - self::KNOWN_ADDRESS_DAYS * 86400)]
        ) !== null;
    }
}
