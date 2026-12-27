<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Database\Database;
use BacklinkChecker\Domain\Url\UrlNormalizer;
use BacklinkChecker\Exceptions\ValidationException;

final class ProjectService
{
    public function __construct(
        private readonly Database $db,
        private readonly UrlNormalizer $normalizer
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        return $this->db->fetchAll(
            'SELECT p.*, pm.role AS membership_role FROM projects p '
            . 'JOIN project_members pm ON pm.project_id = p.id '
            . 'WHERE pm.user_id = ? AND p.archived_at IS NULL ORDER BY p.updated_at DESC',
            [$userId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findForUser(int $projectId, int $userId): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.*, pm.role AS membership_role FROM projects p '
            . 'JOIN project_members pm ON pm.project_id = p.id '
            . 'WHERE p.id = ? AND pm.user_id = ? AND p.archived_at IS NULL',
            [$projectId, $userId]
        );
    }

    public function create(int $userId, string $name, string $rootDomain, ?string $description): int
    {
        $name = trim($name);
        $rootDomain = $this->normalizer->rootDomain($rootDomain);

        if ($name === '') {
            throw new ValidationException('Project name is required', ['message_key' => 'validation.project_name_required']);
        }
        if ($rootDomain === '') {
            throw new ValidationException('Valid root domain is required', ['message_key' => 'validation.root_domain']);
        }

        $now = gmdate('c');

        return $this->db->transaction(function () use ($name, $description, $rootDomain, $userId, $now): int {
            $this->db->execute(
                'INSERT INTO projects(name, description, root_domain, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$name, $description, $rootDomain, $userId, $now, $now]
            );
            $projectId = $this->db->lastInsertId();

            $this->db->execute(
                'INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (?, ?, ?, ?)',
                [$projectId, $userId, 'admin', $now]
            );

            return $projectId;
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function members(int $projectId): array
    {
        return $this->db->fetchAll(
            'SELECT u.id, u.email, u.display_name, pm.role FROM project_members pm '
            . 'JOIN users u ON u.id = pm.user_id WHERE pm.project_id = ? ORDER BY u.display_name',
            [$projectId]
        );
    }

    /**
     * @return array{member_id: int, role: string, previous_role: string|null}|null null if there is no account with this address
     * @throws ValidationException if the only admin would lose the role
     */
    public function addOrUpdateMember(int $projectId, string $email, string $role): ?array
    {
        $email = trim(strtolower($email));
        $role = in_array($role, ['admin', 'editor', 'viewer'], true) ? $role : 'viewer';

        $user = $this->db->fetchOne('SELECT id FROM users WHERE email = ?', [$email]);
        if ($user === null) {
            return null;
        }

        $previous = $this->db->fetchOne('SELECT role FROM project_members WHERE project_id = ? AND user_id = ?', [$projectId, $user['id']]);
        if ($role !== 'admin') {
            $this->requireOtherAdmin($projectId, (int) $user['id']);
        }

        $this->db->execute(
            'INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (?, ?, ?, ?) '
            . 'ON CONFLICT(project_id, user_id) DO UPDATE SET role = excluded.role',
            [$projectId, $user['id'], $role, gmdate('c')]
        );

        return ['member_id' => (int) $user['id'], 'role' => $role, 'previous_role' => $previous === null ? null : (string) $previous['role']];
    }

    /**
     * @return int Id of the user
     * @throws ValidationException if the user is no member or the only admin
     */
    public function removeMember(int $projectId, string $email): int
    {
        $member = $this->db->fetchOne(
            'SELECT u.id FROM project_members pm JOIN users u ON u.id = pm.user_id WHERE pm.project_id = ? AND u.email = ?',
            [$projectId, trim(strtolower($email))]
        );
        if ($member === null) {
            throw new ValidationException('User email not found', ['message_key' => 'validation.user_not_found']);
        }

        $this->requireOtherAdmin($projectId, (int) $member['id']);
        $this->db->execute('DELETE FROM project_members WHERE project_id = ? AND user_id = ?', [$projectId, $member['id']]);

        return (int) $member['id'];
    }

    /**
     * Without an admin nobody could manage the project again.
     */
    private function requireOtherAdmin(int $projectId, int $userId): void
    {
        $admins = array_column($this->db->fetchAll("SELECT user_id FROM project_members WHERE project_id = ? AND role = 'admin'", [$projectId]), 'user_id');
        if (array_map(intval(...), $admins) === [$userId]) {
            throw new ValidationException('A project needs at least one admin', ['message_key' => 'validation.last_admin']);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function notifications(int $projectId): array
    {
        return $this->db->fetchAll('SELECT * FROM notifications WHERE project_id = ? ORDER BY created_at DESC', [$projectId]);
    }

    /**
     * A webhook always gets a secret of its own. With a shared one, a project could pass its signed messages on as those of another project.
     *
     * @return array{id: int, new_secret: string|null} new_secret is set if it was generated here
     */
    public function addNotification(int $projectId, int $createdBy, string $channel, string $destination, string $secret = ''): array
    {
        $channel = strtolower(trim($channel));
        if (!in_array($channel, ['email', 'slack', 'webhook'], true)) {
            throw new ValidationException('Invalid notification channel', ['message_key' => 'validation.channel']);
        }

        $newSecret = $channel === 'webhook' && $secret === '' ? WebhookService::newSecret() : null;
        if ($channel === 'webhook' && $newSecret === null && !WebhookService::isStrongSecret($secret)) {
            throw new ValidationException('The secret needs at least ' . WebhookService::MIN_SECRET_LENGTH . ' characters', ['message_key' => 'validation.secret']);
        }

        $this->db->execute(
            'INSERT INTO notifications(project_id, event_type, channel, destination, secret, created_by, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$projectId, 'scan.completed', $channel, trim($destination), $channel === 'webhook' ? ($newSecret ?? $secret) : null, $createdBy, gmdate('c'), gmdate('c')]
        );

        return ['id' => $this->db->lastInsertId(), 'new_secret' => $newSecret];
    }

    /**
     * @return string|null The new secret, or null if there is no such webhook
     */
    public function rotateWebhookSecret(int $notificationId): ?string
    {
        if ($this->db->fetchOne("SELECT id FROM notifications WHERE id = ? AND channel = 'webhook'", [$notificationId]) === null) {
            return null;
        }

        $secret = WebhookService::newSecret();
        $this->db->execute('UPDATE notifications SET secret = ?, updated_at = ? WHERE id = ?', [$secret, gmdate('c'), $notificationId]);

        return $secret;
    }

    public function deleteNotification(int $notificationId): bool
    {
        if ($this->db->fetchOne('SELECT id FROM notifications WHERE id = ?', [$notificationId]) === null) {
            return false;
        }

        return $this->db->execute('DELETE FROM notifications WHERE id = ?', [$notificationId]);
    }
}
