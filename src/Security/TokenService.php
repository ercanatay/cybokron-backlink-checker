<?php

declare(strict_types=1);

namespace BacklinkChecker\Security;

use BacklinkChecker\Database\Database;
use BacklinkChecker\Exceptions\ValidationException;

final class TokenService
{
    /** Every permission a token can have. "*" stands for all of them. */
    public const SCOPES = ['projects:write', 'scans:read', 'scans:write', 'schedules:write', 'exports:read', 'webhooks:test', 'tokens:manage', '*'];

    /**
     * @param int $ttlDays Lifetime of new tokens; 0 means that they do not expire
     */
    public function __construct(private readonly Database $db, private readonly int $ttlDays = 90)
    {
    }

    /**
     * @param array<int, string> $scopes
     * @return array{plain: string, id: int, expires_at: string|null}
     * @throws ValidationException if a scope is missing or unknown
     */
    public function createToken(int $userId, string $name, array $scopes, ?string $expiresAt = null): array
    {
        $scopes = array_values(array_unique($scopes));
        $unknown = array_diff($scopes, self::SCOPES);
        if ($scopes === [] || $unknown !== []) {
            throw new ValidationException('scopes must be a list of: ' . implode(', ', self::SCOPES), ['message_key' => 'validation.scopes']);
        }

        $expiresAt ??= $this->ttlDays > 0 ? gmdate('c', time() + $this->ttlDays * 86400) : null;
        $plain = 'bct_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $plain);

        $this->db->execute(
            'INSERT INTO api_tokens(user_id, name, token_hash, scopes, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$userId, $name, $hash, json_encode($scopes), $expiresAt, gmdate('c')]
        );

        return ['plain' => $plain, 'id' => $this->db->lastInsertId(), 'expires_at' => $expiresAt];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveToken(string $plain): ?array
    {
        $hash = hash('sha256', $plain);
        $token = $this->db->fetchOne(
            'SELECT t.*, u.email, u.display_name FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE token_hash = ? AND revoked_at IS NULL AND u.is_active = 1',
            [$hash]
        );

        if ($token === null) {
            return null;
        }

        if (!empty($token['expires_at']) && strtotime((string) $token['expires_at']) < time()) {
            return null;
        }

        $this->db->execute('UPDATE api_tokens SET last_used_at = ? WHERE id = ?', [gmdate('c'), $token['id']]);

        return $token;
    }

    /**
     * Tokens of a user that are not revoked, without the secret value.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, name, scopes, created_at, last_used_at, expires_at FROM api_tokens WHERE user_id = ? AND revoked_at IS NULL ORDER BY id',
            [$userId]
        );

        return array_map(static fn (array $row): array => ['scopes' => json_decode((string) $row['scopes'], true)] + $row, $rows);
    }

    /**
     * @return bool False if the user has no such active token
     */
    public function revoke(int $tokenId, int $userId): bool
    {
        if ($this->db->fetchOne('SELECT id FROM api_tokens WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [$tokenId, $userId]) === null) {
            return false;
        }

        return $this->db->execute('UPDATE api_tokens SET revoked_at = ? WHERE id = ?', [gmdate('c'), $tokenId]);
    }

    public function revokeAll(int $userId): void
    {
        $this->db->execute('UPDATE api_tokens SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [gmdate('c'), $userId]);
    }

    /**
     * @param array<int, string> $required
     */
    public function hasScopes(array $required, string $scopesJson): bool
    {
        $granted = json_decode($scopesJson, true);
        if (!is_array($granted)) {
            $granted = [];
        }

        foreach ($required as $scope) {
            if (!in_array($scope, $granted, true) && !in_array('*', $granted, true)) {
                return false;
            }
        }

        return true;
    }
}
