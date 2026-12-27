<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $user = static fn (array $roles, string $locale = 'en-US'): array => [
        'user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'Ada <A>', 'locale' => $locale, 'roles' => $roles],
    ];
    $setting = static fn (string $key, array $value): string => "INSERT INTO settings(key, value_json, updated_at) VALUES ('" . $key . "', '" . str_replace("'", "''", (string) json_encode($value)) . "', '2026-01-01')";
    $updater = static fn (array $state): string => $setting('updater.state', $state + [
        'current_version' => 'v2.1.7',
        'current_commit' => '7b4e6a1c09f2aaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        'current_branch' => 'main',
    ]);
    $scan = static fn (int $id, string $status, int $total, int $processed): string => 'INSERT INTO scans(id, project_id, requested_by, status, provider, root_domain, total_targets, processed_targets, correlation_id, created_at, updated_at) '
        . "VALUES ({$id}, 7, 1, '{$status}', 'moz', 'example.com', {$total}, {$processed}, 'c', '2026-12-14T09:20:00+00:00', '2026-01-01')";

    $data = [
        "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'Acme <Inc.>', 'www.example.com', 1, '2026-01-01', '2026-01-01')",
        "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (7, 1, 'editor', '2026-01-01')",
        $scan(5, 'cancelled', 250, 90),
        $scan(6, 'running', 500, 312),
        $setting('retention.days', ['days' => 45]),
        $setting('telemetry.enabled', ['enabled' => true]),
        $updater([]),
    ];

    $contains = static function (array $response, array $expected, array $unexpected = []) use ($t): void {
        foreach ($expected as $text) {
            $t->assertTrue(str_contains($response['body'], $text), 'missing: ' . $text);
        }
        foreach ($unexpected as $text) {
            $t->assertTrue(!str_contains($response['body'], $text), 'unexpected: ' . $text);
        }
        $t->assertSame(1, substr_count($response['body'], '<h1'), 'one h1');
    };

    $t->test('invalid project keeps the entered values and the real settings', static function () use ($t, $request, $contains, $user, $data): void {
        $post = ['name' => 'New "one"', 'root_domain' => ' ', 'description' => '</textarea><b>'];
        $response = $request('/projects', ['method' => 'POST', 'session' => $user(['admin']), 'post' => $post, 'sql' => $data]);
        $t->assertSame(422, $response['status']);
        $contains($response, [
            'Invalid root domain',
            'name="name" value="New &quot;one&quot;" required dir="auto">',
            'aria-describedby="project-root-domain-hint" aria-invalid="true">',
            '&lt;/textarea&gt;&lt;b&gt;</textarea>',
            'name="retention_days" value="45" min="1" max="3650"',
            'name="telemetry" value="1" checked>',
            'href="/scans/6"',
        ]);

        $response = $request('/projects', ['method' => 'POST', 'session' => $user(['editor']), 'post' => ['name' => '', 'root_domain' => 'new.example'], 'sql' => $data]);
        $t->assertSame(422, $response['status']);
        $contains($response, [
            'Project name is required',
            'name="name" value="" required dir="auto" aria-invalid="true">',
            'name="root_domain" value="new.example"',
            'name="retention_days" value="45" readonly',
            'name="telemetry" value="1" checked disabled>',
        ], ['id="updater"']);
    });

    $t->test('only editors and administrators create projects', static function () use ($t, $request, $contains, $user): void {
        $locked = 'Only an editor or administrator can create projects.';
        $post = ['name' => 'P', 'root_domain' => 'example.com'];
        $token = "INSERT INTO api_tokens(user_id, name, token_hash, scopes, created_at) VALUES (1, 'T', '" . hash('sha256', 'bct_test') . "', '[\"*\"]', '2026-01-01')";
        foreach (['admin' => true, 'editor' => true, 'viewer' => false, '' => false] as $role => $isAllowed) {
            $roles = array_filter([$role]);
            $grant = ['DELETE FROM user_roles', $token, "INSERT INTO user_roles(user_id, role_id, created_at) SELECT 1, id, '2026-01-01' FROM roles WHERE name = '{$role}'"];
            $count = ['sql' => $grant, 'query' => 'SELECT COUNT(*) AS c FROM projects'];

            $web = $request('/projects', ['method' => 'POST', 'session' => $user($roles), 'post' => $post] + $count);
            $api = $request('/api/v1/projects', ['method' => 'POST', 'post' => $post, 'server' => ['HTTP_AUTHORIZATION' => 'Bearer bct_test']] + $count);
            $t->assertSame($isAllowed ? [302, 1, 201, 1] : [403, 0, 403, 0], [$web['status'], (int) $web['rows'][0]['c'], $api['status'], (int) $api['rows'][0]['c']], 'role ' . $role);

            $page = $request('/dashboard', ['session' => $user($roles), 'sql' => $grant]);
            $contains($page, $isAllowed ? ['Create your first project'] : [$locked, 'Ask a project admin to add you as a member.'], $isAllowed ? [$locked] : ['Create your first project']);
            $t->assertSame(!$isAllowed, preg_match('~action="/projects">\s*<input[^>]*>\s*<fieldset disabled>~', $page['body']) === 1);
        }
    });

    $t->test('only an administrator sees the updater and can edit global settings', static function () use ($t, $request, $contains, $user, $data): void {
        foreach ([[], ['editor', 'viewer']] as $roles) {
            $response = $request('/dashboard', ['session' => $user($roles), 'sql' => $data]);
            $t->assertSame(200, $response['status']);
            $contains(
                $response,
                ['value="45" readonly', 'checked disabled>', 'Only an administrator can change this.', 'action="/settings"', 'action="/api-tokens"', 'action="/logout"'],
                ['updater', 'Automatic Updater', '7b4e6a1c09f2', 'From 1 to 3650 days.']
            );
        }

        $contains(
            $request('/dashboard', ['session' => $user(['admin']), 'sql' => $data]),
            ['href="#updater"', 'id="updater"', 'action="/settings/updater/check"', 'action="/settings/updater/apply"', 'From 1 to 3650 days.'],
            [' readonly', ' disabled']
        );
    });

    $t->test('new token is shown only once', static function () use ($t, $request, $user): void {
        $created = $request('/api-tokens', ['method' => 'POST', 'session' => $user([]), 'post' => ['name' => 'T', 'scopes' => "scans:read, scans:write,\n exports:read"]]);
        $t->assertSame(302, $created['status']);
        $token = (string) ($created['session']['new_token'] ?? '');
        $t->assertTrue(str_starts_with($token, 'bct_'));

        $first = $request('/dashboard', ['session' => $created['session']]);
        $t->assertSame(1, substr_count($first['body'], $token), 'shown on the first page');
        $t->assertSame(1, substr_count($first['body'], 'Token created. Save it now'), 'one message');
        $t->assertTrue(str_contains($first['body'], 'data-copied="Copied"'));
        $t->assertTrue(!str_contains((string) json_encode($first['session']), $token), 'removed from the session');

        $second = $request('/dashboard', ['session' => $first['session']]);
        $t->assertSame(200, $second['status']);
        $t->assertTrue(!str_contains($second['body'], 'bct_') && !str_contains($second['body'], 'class="token"'), 'gone on the next page');
    });

    $t->test('dashboard lists projects and scans in the user locale', static function () use ($request, $contains, $user, $data): void {
        $contains($request('/dashboard', ['session' => $user([]), 'sql' => $data]), [
            // "break" lets a long name without spaces wrap inside the page.
            "<p class=\"muted break\">Welcome back, \u{2068}Ada &lt;A&gt;\u{2069}.",
            '<strong class="break"><bdi>Acme &lt;Inc.&gt;</bdi></strong>',
            'www<wbr>.example<wbr>.com',
            '<th scope="col" class="w-14">Role</th>',
            '<span class="tag role">Editor</span>',
            "<p class=\"muted small break\">The last 10 scans in \u{2068}Acme &lt;Inc.&gt;\u{2069}.",
            '<span class="badge running">',
            '<progress max="500" value="312" aria-label="Processed">',
            '<progress max="250" value="90" class="stopped" aria-label="Processed">',
            '<time datetime="2026-12-14T09:20:00Z">',
            '<option value="en-US" selected>English (US)</option>',
            '<option value="ar-SA">العربية</option>',
        ]);
        $contains($request('/dashboard', ['session' => $user([], 'tr-TR'), 'sql' => $data]), [
            '>Düzenleyici</span>',
            'İptal edildi</span>',
            '<option value="tr-TR" selected>Türkçe</option>',
        ]);
    });

    $t->test('empty dashboard explains the next step', static function () use ($request, $contains, $user, $data): void {
        $contains(
            $request('/dashboard', ['session' => $user(['editor'])]),
            ['No projects found.', 'Create your first project', 'No scans yet.'],
            ['The last 10 scans', '<table']
        );
        $contains(
            $request('/dashboard', ['session' => $user(['editor']), 'sql' => [$data[0], $data[1]]]),
            ['The last 10 scans', 'No scans yet.', 'Open a project to queue its first scan.']
        );
    });

    $t->test('updater panel shows every state', static function () use ($request, $contains, $user, $updater): void {
        $panel = static fn (array $state): array => $request('/dashboard', ['session' => $user(['admin']), 'sql' => [$updater($state)]]);
        $quietApply = '<button type="submit" class="btn quiet" data-confirm="updater-confirm">Apply update</button>';

        $contains($panel(['latest_version' => 'v2.2.0', 'latest_url' => 'https://releases.example/"x', 'update_available' => true, 'last_checked_at' => '2026-12-14T09:00:00+00:00', 'last_check_status' => 'update_available', 'last_apply_status' => 'rolled_back', 'last_apply_error' => 'health <check>']), [
            'Version 2.2.0 can replace 2.1.7.',
            'main@7b4e6a1c09f2<',
            '<time datetime="2026-12-14T09:00:00Z">',
            'Update found',
            'Rolled back',
            '<p>Last apply error</p><p class="mono break" dir="ltr">health &lt;check&gt;</p>',
            'href="https://releases.example/&quot;x" target="_blank" rel="noopener noreferrer"',
            '(opens in a new tab)',
            '<button type="submit" class="btn" data-confirm="updater-confirm">',
            'Install version 2.2.0?',
            'tries to restore version 2.1.7.',
            '<button type="submit" form="updater-apply" class="btn">',
        ], [$quietApply]);
        $contains(
            $panel(['latest_version' => 'v2.1.7', 'last_check_status' => 'up_to_date', 'last_apply_status' => 'success', 'restart_required' => true]),
            ['Up to date', 'Succeeded', '<div class="flash warn" role="status">', 'Process restart is required after update.', $quietApply],
            ['can replace', 'Open latest release', 'flash error']
        );
        $contains(
            $panel(['last_check_status' => 'check_error', 'last_check_error' => 'timeout', 'last_apply_status' => 'failed']),
            ['Check failed', '<p>Last check error</p>', '>Failed</span>', 'Not available', '<h2 id="updater-confirm-title">Apply update</h2>', $quietApply],
            ['Install version']
        );
        $contains($panel(['last_check_status' => 'ahead_of_release']), ['Newer than the latest release'], ['updater.status.']);
    });

    $t->test('update without a known current version has complete texts', static function () use ($request, $contains, $user, $updater): void {
        // The repository of the suite may have a tag, so this state is only reachable when git finds none.
        $response = $request('/dashboard', ['session' => $user(['admin']), 'sql' => [$updater(['latest_version' => 'v9.9.9', 'update_available' => true, 'current_version' => ''])], 'env' => ['PATH' => '/nonexistent']]);
        $contains(
            $response,
            ['<p>Update available</p></div>', 'Install version 9.9.9?', 'the updater tries to restore the version that is running now.'],
            ['can replace', 'restore version .']
        );
    });

    $t->test('slash shortcut skips hidden fields', static function () use ($t, $request, $contains, $user): void {
        $contains($request('/dashboard', ['session' => $user([])]), ['<script src="/assets/dashboard.js?v=']);
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/dashboard.js');
        $t->assertTrue(str_contains($script, 'querySelector(\'input:not([type="hidden"]), textarea\')'));
    });
};
