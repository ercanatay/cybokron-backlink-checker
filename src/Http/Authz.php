<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

/**
 * What a user may do, in the workspace and in a project they are a member of. The web pages and the API ask the same questions here.
 */
final class Authz
{
    /**
     * @param array<string, mixed> $user
     */
    public static function isAdmin(array $user): bool
    {
        $roles = $user['roles'] ?? [];

        return is_array($roles) && in_array('admin', $roles, true);
    }

    /**
     * Viewers only read, and so does an account without a role.
     *
     * @param array<string, mixed> $user
     */
    public static function canCreateProjects(array $user): bool
    {
        return array_intersect(['admin', 'editor'], (array) ($user['roles'] ?? [])) !== [];
    }

    /**
     * Queue and cancel scans, add schedules and notifications. Viewers only read.
     *
     * @param array<string, mixed> $project Project with the membership_role of $user
     * @param array<string, mixed> $user
     */
    public static function canEditProject(array $project, array $user): bool
    {
        return self::isAdmin($user) || in_array($project['membership_role'] ?? null, ['admin', 'editor'], true);
    }

    /**
     * @param array<string, mixed> $project Project with the membership_role of $user
     * @param array<string, mixed> $user
     */
    public static function canManageMembers(array $project, array $user): bool
    {
        return self::isAdmin($user) || ($project['membership_role'] ?? null) === 'admin';
    }
}
