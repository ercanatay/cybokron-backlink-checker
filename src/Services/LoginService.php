<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

/**
 * Checks e-mail address and password, the same way for the login form and the API.
 */
final class LoginService
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly AuditService $audit
    ) {
    }

    /**
     * @return array<string, mixed>|null The account with its roles
     */
    public function attempt(string $email, string $password): ?array
    {
        $user = $this->auth->authenticate($email, $password);
        if ($user === null) {
            // The address may be a mistyped password, so only the id of a known account is written down.
            $userId = $this->auth->userIdByEmail($email);
            $this->audit->log(null, 'auth.login.failed', 'user', $userId === null ? null : (string) $userId);
        }

        return $user;
    }
}
