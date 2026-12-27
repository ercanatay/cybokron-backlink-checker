<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $project = static fn (int $id, string $archivedAt = 'NULL'): string => 'INSERT INTO projects(id, name, root_domain, created_by, archived_at, created_at, updated_at) '
        . "VALUES ({$id}, 'P', 'example.com', 1, {$archivedAt}, '2026-01-01', '2026-01-01')";
    $member = static fn (int $id, string $role): string => "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES ({$id}, 1, '{$role}', '2026-01-01')";
    $save = static fn (array $sql, array $roles = [], bool $csrf = true): array => $request('/projects/7/saved-views', [
        'method' => 'POST',
        'session' => ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => $roles]],
        'post' => ['name' => 'Mine', 'status' => 'ok', 'link_type' => '', 'search' => 'x', 'sort' => 'da_desc'],
        'csrf' => $csrf,
        'sql' => $sql,
        'query' => 'SELECT user_id, project_id, name, filters_json FROM saved_views',
    ]);

    $t->test('saved views need access to the project', static function () use ($t, $save, $project, $member): void {
        $cases = [
            'not a member' => [$project(7), $project(8), $member(8, 'admin')],
            'missing project' => [$project(8), $member(8, 'admin')],
            'archived project' => [$project(7, "'2026-01-02'"), $member(7, 'admin')],
        ];
        foreach ($cases as $name => $sql) {
            foreach ([[], ['admin']] as $roles) {
                $response = $save($sql, $roles);
                $t->assertSame(404, $response['status'], $name);
                $t->assertTrue(str_contains($response['body'], 'Page not found'), $name);
                $t->assertSame([], $response['rows'], $name);
                $t->assertSame(null, $response['session']['_flash'] ?? null, $name);
            }
        }
    });

    $t->test('every project member can save a view', static function () use ($t, $save, $project, $member): void {
        foreach (['viewer', 'editor', 'admin'] as $role) {
            $response = $save([$project(7), $member(7, $role)]);
            $t->assertSame(302, $response['status'], $role);
            $t->assertSame([[
                'user_id' => 1,
                'project_id' => 7,
                'name' => 'Mine',
                'filters_json' => '{"status":"ok","link_type":"","search":"x","sort":"da_desc"}',
            ]], $response['rows'], $role);
        }

        $response = $save([$project(7), $member(7, 'viewer')], [], false);
        $t->assertSame(400, $response['status'], 'CSRF check stays');
        $t->assertSame([], $response['rows']);
    });
};
