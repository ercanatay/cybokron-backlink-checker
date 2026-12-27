<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $session = ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => []]];
    $sql = static fn (string $role): array => [
        "DELETE FROM user_roles",
        "INSERT INTO api_tokens(user_id, name, token_hash, scopes, created_at) VALUES (1, 'T', '" . hash('sha256', 'bct_test') . "', '[\"*\"]', '2026-01-01')",
        "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '2026-01-01', '2026-01-01'), (8, 'Q', 'example.com', 1, '2026-01-01', '2026-01-01')",
        'INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (' . ($role === 'outsider' ? "8, 1, 'admin'" : "7, 1, '{$role}'") . ", '2026-01-01')",
        "INSERT INTO scans(id, project_id, requested_by, status, provider, root_domain, total_targets, correlation_id, created_at, updated_at) VALUES (5, 7, 1, 'running', 'moz', 'example.com', 1, 'c', '2026-01-01', '2026-01-01')",
    ];
    $targets = 'https://example.org/a';
    // Path, fields, and the status for outsider, viewer, editor and admin.
    $cases = [
        'web scan' => ['/projects/7/scans', ['urls' => $targets], [404, 403, 302, 302]],
        'web schedule' => ['/projects/7/schedules', ['name' => 'S', 'targets' => $targets], [404, 403, 302, 302]],
        'web notification' => ['/projects/7/notifications', ['channel' => 'email', 'destination' => 'a@example.com'], [404, 403, 302, 302]],
        'web member' => ['/projects/7/members', ['email' => 'nobody@example.com'], [404, 403, 403, 302]],
        'web member removal' => ['/projects/7/members/remove', ['email' => 'nobody@example.com'], [404, 403, 403, 302]],
        'web cancel' => ['/scans/5/cancel', [], [404, 403, 302, 302]],
        'api scan' => ['/api/v1/scans', ['project_id' => 7, 'urls' => $targets], [403, 403, 202, 202]],
        'api schedule' => ['/api/v1/schedules', ['project_id' => 7, 'targets' => $targets], [403, 403, 201, 201]],
        'api member removal' => ['/api/v1/projects/7/members/remove', ['email' => 'nobody@example.com'], [403, 403, 403, 422]],
        'api webhook test' => ['/api/v1/webhooks/test', ['project_id' => 7, 'url' => 'http://127.0.0.1/'], [403, 403, 502, 502]],
        'api cancel' => ['/api/v1/scans/5/cancel', [], [404, 403, 200, 200]],
    ];
    $changes = "SELECT (SELECT COUNT(*) FROM scans) + (SELECT COUNT(*) FROM schedules) + (SELECT COUNT(*) FROM notifications) + (SELECT COUNT(*) FROM jobs) + (SELECT COUNT(*) FROM scans WHERE status = 'cancelled') AS total";

    $t->test('every write needs the project role, on the web and in the API', static function () use ($t, $request, $session, $sql, $cases, $changes): void {
        foreach ($cases as $name => [$path, $fields, $statuses]) {
            foreach (['outsider', 'viewer', 'editor', 'admin'] as $index => $role) {
                foreach ([$path, $path . '/'] as $spelling) {
                    $response = $request($spelling, [
                        'method' => 'POST',
                        'post' => $fields,
                        'sql' => $sql($role),
                        'query' => $changes,
                    ] + (str_starts_with($name, 'api') ? ['server' => ['HTTP_AUTHORIZATION' => 'Bearer bct_test']] : ['session' => $session]));
                    $t->assertSame($statuses[$index], $response['status'], $name . ' as ' . $role);
                    if ($statuses[$index] >= 400) {
                        $t->assertSame(1, (int) $response['rows'][0]['total'], $name . ' as ' . $role . ' changes nothing');
                    }
                }
            }
        }
    });

    $t->test('a webhook test without a project needs one that can be edited', static function () use ($t, $request, $sql): void {
        $status = static fn (array $rows, array $post = []): int => $request('/api/v1/webhooks/test', ['method' => 'POST', 'post' => $post + ['url' => 'http://127.0.0.1/'], 'sql' => $rows, 'server' => ['HTTP_AUTHORIZATION' => 'Bearer bct_test']])['status'];
        $t->assertSame(403, $status($sql('viewer')));
        $t->assertSame(502, $status($sql('editor')), 'allowed; the target is blocked');
        $t->assertSame(502, $status($sql('outsider')), 'admin of another project');
        $t->assertSame(403, $status([...$sql('outsider'), 'DELETE FROM project_members']), 'no project at all');
        $t->assertSame(502, $status(array_slice($sql('viewer'), 1)), 'global administrator');
        foreach (['0', '', 'x', '99'] as $projectId) {
            $t->assertSame(403, $status($sql('editor'), ['project_id' => $projectId]), 'project ' . $projectId);
        }
    });

    $t->test('a scan of another project looks like a missing one', static function () use ($t, $request, $session, $sql): void {
        foreach (['/scans/%d' => 'GET', '/scans/%d/export' => 'GET', '/scans/%d/cancel' => 'POST', '/api/v1/scans/%d' => 'GET', '/api/v1/scans/%d/results' => 'GET', '/api/v1/scans/%d/cancel' => 'POST'] as $path => $method) {
            $read = static function (int $id) use ($request, $session, $sql, $path, $method): array {
                $response = $request(sprintf($path, $id), ['method' => $method, 'session' => $session, 'sql' => $sql('outsider'), 'server' => ['HTTP_AUTHORIZATION' => 'Bearer bct_test']]);

                return [$response['status'], preg_replace('/value="[0-9a-f]{64}"/', '', $response['body'])];
            };
            $foreign = $read(5);
            $t->assertSame(404, $foreign[0], $path);
            $t->assertSame($foreign, $read(99), $path);
        }
    });

    $t->test('a viewer can still read through the API', static function () use ($t, $request, $sql): void {
        foreach (['/api/v1/scans/5', '/api/v1/scans/5/results'] as $path) {
            $t->assertSame(200, $request($path, ['sql' => $sql('viewer'), 'server' => ['HTTP_AUTHORIZATION' => 'Bearer bct_test']])['status'], $path);
        }
    });
};
