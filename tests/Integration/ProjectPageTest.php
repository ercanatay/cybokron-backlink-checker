<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $user = static fn (array $roles = [], string $locale = 'en-US'): array => [
        'user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'Ada', 'locale' => $locale, 'roles' => $roles],
    ];
    $project = static fn (string $role): array => [
        "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'Acme <Inc.>', 'www.example.com', 1, '2026-01-01', '2026-01-01')",
        "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (7, 1, '{$role}', '2026-01-01')",
    ];
    $scan = static fn (int $id, string $status, int $total, int $processed): string => 'INSERT INTO scans(id, project_id, requested_by, status, provider, root_domain, total_targets, processed_targets, correlation_id, created_at, updated_at) '
        . "VALUES ({$id}, 7, 1, '{$status}', 'moz', 'example.com', {$total}, {$processed}, 'c', '2026-01-01', '2026-01-01')";
    $schedule = static fn (string $name, string $nextRun): string => 'INSERT INTO schedules(project_id, name, root_domain, targets_json, rrule, timezone, next_run_at, created_by, created_at, updated_at) '
        . "VALUES (7, '{$name}', 'example.com', '[]', 'FREQ=WEEKLY;BYDAY=MO', 'UTC', '{$nextRun}', 1, '2026-01-01', '2026-01-01')";
    $view = static fn (string $name, string $json, int $userId = 1): string => 'INSERT INTO saved_views(user_id, project_id, name, filters_json, created_at, updated_at) '
        . "VALUES ({$userId}, 7, '{$name}', '{$json}', '2026-01-01', '2026-01-01')";
    $notification = static fn (string $channel, string $destination): string => 'INSERT INTO notifications(project_id, event_type, channel, destination, secret, created_by, created_at, updated_at) '
        . "VALUES (7, 'scan.completed', '{$channel}', '{$destination}', 'hidden-secret', 1, '2026-01-01', '2026-01-01')";

    $contains = static function (array $response, array $expected, array $unexpected = []) use ($t): void {
        $t->assertSame(200, $response['status']);
        foreach ($expected as $text) {
            $t->assertTrue(str_contains($response['body'], $text), 'missing: ' . $text);
        }
        foreach ($unexpected as $text) {
            $t->assertTrue(!str_contains($response['body'], $text), 'unexpected: ' . $text);
        }
        $t->assertSame(1, substr_count($response['body'], '<h1'), 'one h1');
        preg_match_all('/ id="([^"]+)"/', $response['body'], $ids);
        $t->assertSame(array_unique($ids[1]), $ids[1], 'unique ids');
    };

    $t->test('forms the role cannot use are locked and say why', static function () use ($t, $request, $contains, $user, $project): void {
        $reasons = [
            'scans' => 'Your role is Viewer. Ask a project editor or admin to queue a scan.',
            'notifications' => 'Only a project editor or admin can add notifications.',
            'members' => 'Only a project admin can add or change members.',
            'schedules' => 'Only a project editor or admin can add schedules.',
        ];
        $cases = [
            ['viewer', [], ['scans', 'notifications', 'members', 'schedules']],
            ['editor', [], ['members']],
            ['admin', [], []],
            ['viewer', ['admin'], []],
        ];
        foreach ($cases as [$role, $globalRoles, $locked]) {
            $response = $request('/projects/7', ['session' => $user($globalRoles), 'sql' => $project($role)]);
            $contains($response, array_map(static fn (string $form): string => $reasons[$form], $locked), array_values(array_diff_key($reasons, array_flip($locked))));
            foreach (['scans', 'notifications', 'members', 'schedules', 'saved-views'] as $form) {
                $t->assertSame(1, preg_match('~<form method="post" action="/projects/7/' . $form . '">(.*?)</form>~s', $response['body'], $match), $form);
                $isLocked = in_array($form, $locked, true);
                $t->assertSame($isLocked, str_contains($match[1], '<fieldset disabled>'), $role . ' ' . $form);
                $t->assertSame($isLocked, str_contains($match[1], 'class="btn" disabled>'), $role . ' ' . $form . ' button');
                $t->assertTrue(str_contains($match[1], 'name="_csrf"'), $form . ' token');
            }
        }
    });

    $t->test('the server still checks the role behind the locked forms', static function () use ($t, $request, $user, $project): void {
        $posts = [
            'scans' => ['urls' => 'https://example.org/a'],
            'notifications' => ['channel' => 'email', 'destination' => 'a@example.com'],
            'members' => ['email' => 'nobody@example.com', 'role' => 'admin'],
            'schedules' => ['name' => 'S', 'targets' => 'https://example.org/a'],
        ];
        $expected = ['viewer' => [403, 403, 403, 403], 'editor' => [302, 302, 403, 302], 'admin' => [302, 302, 302, 302]];
        foreach ($expected as $role => $statuses) {
            foreach (array_keys($posts) as $index => $form) {
                $response = $request('/projects/7/' . $form, ['method' => 'POST', 'session' => $user(), 'post' => $posts[$form], 'sql' => $project($role)]);
                $t->assertSame($statuses[$index], $response['status'], $role . ' ' . $form);
            }
        }
    });

    $t->test('project page lists its records escaped and in readable form', static function () use ($request, $contains, $user, $project, $scan, $schedule, $view, $notification): void {
        $sql = [
            ...$project('admin'),
            $scan(5, 'cancelled', 250, 90),
            $scan(6, 'running', 500, 312),
            $schedule('Weekly <b>', '2026-12-21T09:00:00+00:00'),
            $schedule('Not planned', ''),
            $view('Strong <i>', '{"status":"","link_type":"dofollow","search":"","sort":"da_desc"}'),
            $view('Second', '{"status":"fetch_error","link_type":"","search":"<u>","sort":"id_desc"}'),
            $view('Old free text', '{"status":"timeout <x>"}'),
            $view('Broken', '{'),
            $notification('webhook', 'https://hooks.example/a?b=<c>'),
        ];
        $contains($request('/projects/7', ['session' => $user(), 'sql' => $sql]), [
            '<title>Acme &lt;Inc.&gt; - Cybokron Backlink Checker</title>',
            '<a href="/projects/7" aria-current="page"><bdi>Acme &lt;Inc.&gt;</bdi></a>',
            '<bdi>Acme &lt;Inc.&gt;</bdi></h1>',
            'www<wbr>.example<wbr>.com',
            'action="/logout"',
            '<span class="badge running">',
            '<progress max="500" value="312" aria-label="Processed">',
            '<progress max="250" value="90" class="stopped" aria-label="Processed">',
            '<a href="/scans/6">Scan details<span class="sr"> #6</span></a>',
            '<bdi>Weekly &lt;b&gt;</bdi>',
            'FREQ=WEEKLY;<wbr>BYDAY=MO',
            '<time datetime="2026-12-21T09:00:00Z">',
            'Not available',
            '<bdi>Strong &lt;i&gt;</bdi>',
            '<span class="tag">Sort: DA, high to low</span>',
            '<span class="tag">Link type: Dofollow</span>',
            '<span class="tag">Status: Fetch error</span>',
            'Search: <bdi>&lt;u&gt;</bdi></span>',
            'Status: <bdi>timeout &lt;x&gt;</bdi></span>',
            '<span class="tag">Sort: Newest</span>',
            '<span class="tag">Webhook</span>',
            'https://<wbr>hooks<wbr>.example/<wbr>a?<wbr>b=&lt;c&gt;',
            '<span class="tag role">Admin</span>',
        ], ['hidden-secret', 'aria-invalid', 'No scans yet.', 'filters_json', 'da_desc"}']);

        $contains($request('/projects/7', ['session' => $user([], 'tr-TR'), 'sql' => $sql]), ['İptal edildi</span>', 'Sırala: DA, yüksekten düşüğe', '>Admin</span>']);
    });

    $t->test('saved view form offers the filter values as choices', static function () use ($t, $request, $user, $project): void {
        $body = $request('/projects/7', ['session' => $user(), 'sql' => $project('viewer')])['body'];
        $options = static function (string $id) use ($t, $body): array {
            $t->assertSame(1, preg_match('~<select id="' . $id . '".*?</select>~s', $body, $select), $id);
            preg_match_all('~<option value="([^"]*)"~', $select[0], $values);

            return $values[1];
        };
        $t->assertSame(['id_desc', 'da_desc'], $options('view-sort'));
        $t->assertSame(['', 'ok', 'fetch_error', 'empty_body', 'parse_error'], $options('view-status'));
        $t->assertSame(['', 'dofollow', 'nofollow', 'ugc', 'sponsored', 'none'], $options('view-link-type'));
        $t->assertSame(['email', 'slack', 'webhook'], $options('notification-channel'));
        $t->assertSame(['viewer', 'editor', 'admin'], $options('member-role'));
        $t->assertSame(['moz'], $options('scan-provider'));
    });

    $t->test('empty project explains the next steps', static function () use ($request, $contains, $user, $project, $view): void {
        $otherUser = "INSERT INTO users(id, email, password_hash, display_name, created_at, updated_at) VALUES (2, 'b@example.com', 'x', 'B', '2026-01-01', '2026-01-01')";
        $contains(
            $request('/projects/7', ['session' => $user(), 'sql' => [...$project('admin'), $otherUser, $view('Of someone else', '{}', 2)]]),
            ['Paste the pages you want to check', 'No schedules yet.', 'No saved views yet.', 'No notifications yet.'],
            ['Newest first', 'Of someone else', 'class="flash']
        );
    });

    $t->test('rejected form marks its field once', static function () use ($t, $request, $user, $project): void {
        $cases = [
            ['scans', ['urls' => ''], 'scan-urls', 'At least one valid URL is required'],
            ['scans', ['urls' => 'https://example.org/a', 'root_domain' => ''], 'scan-root-domain', 'Invalid root domain'],
            ['schedules', ['name' => 'S', 'rrule' => 'FREQ=DAILY'], 'schedule-rrule', 'Unsupported RRULE'],
            ['schedules', ['name' => 'S', 'timezone' => 'Mars/Base', 'targets' => 'https://example.org/a'], 'schedule-timezone', 'Invalid time zone'],
            ['schedules', ['name' => 'S', 'targets' => ' '], 'schedule-targets', 'At least one valid URL is required'],
            ['schedules', ['name' => 'S', 'targets' => 'https://example.org/a', 'root_domain' => ''], 'schedule-root-domain', 'Invalid root domain'],
            ['notifications', ['channel' => 'sms', 'destination' => '1'], 'notification-channel', 'Invalid notification channel'],
            ['notifications', ['channel' => 'webhook', 'destination' => 'https://hooks.example/a', 'secret' => 'short'], 'notification-secret', 'The secret needs at least 16 characters'],
        ];
        foreach ($cases as [$form, $post, $id, $message]) {
            $rejected = $request('/projects/7/' . $form, ['method' => 'POST', 'session' => $user(), 'post' => $post, 'sql' => $project('admin')]);
            $t->assertSame(302, $rejected['status'], $id);

            $page = $request('/projects/7', ['session' => $rejected['session'], 'sql' => $project('admin')]);
            $t->assertTrue(str_contains($page['body'], '<div class="flash error" role="alert">') && str_contains($page['body'], $message), $id);
            $t->assertSame(1, substr_count($page['body'], 'aria-invalid'), $id);
            $t->assertSame(1, preg_match('~<[^>]* id="' . $id . '"[^>]* aria-invalid="true">~', $page['body']), $id);

            $next = $request('/projects/7', ['session' => $page['session'], 'sql' => $project('admin')]);
            $t->assertTrue(!str_contains($next['body'], 'aria-invalid') && !str_contains($next['body'], $message), $id . ' is gone');
        }

        // A later success message must not keep the mark of an earlier error.
        $rejected = $request('/projects/7/scans', ['method' => 'POST', 'session' => $user(), 'post' => ['urls' => ''], 'sql' => $project('admin')]);
        $saved = $request('/projects/7/saved-views', ['method' => 'POST', 'session' => $rejected['session'], 'post' => ['name' => 'V'], 'sql' => $project('admin')]);
        $page = $request('/projects/7', ['session' => $saved['session'], 'sql' => $project('admin')]);
        $t->assertTrue(str_contains($page['body'], 'Saved view added') && !str_contains($page['body'], 'aria-invalid'));
    });

    $t->test('adding a member does not tell whether an account exists', static function () use ($t, $request, $user, $project): void {
        $sql = [...$project('admin'), "INSERT INTO users(id, email, password_hash, display_name, created_at, updated_at) VALUES (2, 'b@example.com', 'x', 'B', '2026-01-01', '2026-01-01')"];
        $add = static fn (string $email, array $more = [], string $query = 'SELECT user_id, role FROM project_members ORDER BY user_id'): array => $request('/projects/7/members', ['method' => 'POST', 'session' => $user(), 'post' => ['email' => $email, 'role' => 'editor'], 'sql' => [...$sql, ...$more], 'query' => $query]);

        $known = $add('B@example.com');
        $unknown = $add('nobody@example.com');
        $t->assertSame(['type' => 'success', 'message' => 'If an account with this email exists, it now has this role in the project.'], $known['session']['_flash']);
        $drop = static fn (array $response): array => [$response['status'], $response['headers']['location'], array_diff_key($response['session'], ['_csrf_token' => 1, 'signed_in_at' => 1])];
        $t->assertSame($drop($known), $drop($unknown));
        $t->assertSame([[1, 'admin'], [2, 'editor']], array_map(static fn (array $row): array => [(int) $row['user_id'], $row['role']], $known['rows']));
        $t->assertSame(1, count($unknown['rows']));

        if (3600 - time() % 3600 < 5) {
            sleep(6);
        }
        $used = static fn (int $hits): array => ["INSERT INTO rate_limits(key, window_started_at, hit_count) VALUES ('members:1', '" . gmdate('c', time() - time() % 3600) . "', {$hits})"];
        $t->assertSame(2, count($add('b@example.com', $used(29))['rows']), 'the last one within the limit');
        $limited = $add('b@example.com', $used(30));
        $t->assertSame([1, 'Too many requests. Wait a while, then try again.'], [count($limited['rows']), $limited['session']['_flash']['message']]);
        $logged = "SELECT action FROM audit_logs WHERE action = 'rate_limit.exceeded'";
        $t->assertSame([1, 0], [count($add('b@example.com', $used(30), $logged)['rows']), count($add('b@example.com', $used(31), $logged)['rows'])], 'written once per window');
    });

    $t->test('a generated webhook secret is shown only once', static function () use ($t, $request, $user, $project): void {
        $add = static fn (array $post): array => $request('/projects/7/notifications', ['method' => 'POST', 'session' => $user(), 'post' => $post + ['channel' => 'webhook', 'destination' => 'https://hooks.example/a'], 'sql' => $project('editor'), 'query' => 'SELECT secret FROM notifications']);
        $created = $add([]);
        $secret = (string) $created['rows'][0]['secret'];
        $t->assertTrue(str_starts_with($secret, 'whsec_'));
        $page = static fn (array $session): array => $request('/projects/7', ['session' => $session, 'sql' => $project('editor')]);
        $first = $page($created['session']);
        $t->assertSame(1, substr_count($first['body'], $secret));
        $t->assertTrue(str_contains($first['body'], 'Webhook secret created. Save it now'));
        $second = $page($first['session']);
        $t->assertTrue(!str_contains($second['body'], 'whsec_') && !str_contains($second['body'], 'class="token"'));

        $own = $add(['secret' => 'a-secret-of-my-own']);
        $t->assertSame('a-secret-of-my-own', $own['rows'][0]['secret']);
        $t->assertTrue(!str_contains($page($own['session'])['body'], 'a-secret-of-my-own'));
        $t->assertSame([], $add(['secret' => 'short'])['rows']);
        $t->assertSame([['secret' => null]], $add(['channel' => 'email', 'destination' => 'a@example.com', 'secret' => 'short'])['rows'], 'other channels have no signature');
    });

    $t->test('only editors see complete notification addresses', static function () use ($t, $request): void {
        $session = ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => []]];
        foreach (['viewer' => false, 'editor' => true, 'admin' => true] as $role => $complete) {
            $body = str_replace('<wbr>', '', $request('/projects/7', ['session' => $session, 'sql' => [
                "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '2026-01-01', '2026-01-01')",
                "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (7, 1, '{$role}', '2026-01-01')",
                "INSERT INTO notifications(project_id, event_type, channel, destination, secret, created_by, created_at, updated_at) VALUES (7, 'scan.completed', 'slack', 'https://hooks.slack.com/services/T0/B0/token', 'signing-secret', 1, '2026-01-01', '2026-01-01'), (7, 'scan.completed', 'email', 'private.person@example.org', NULL, 1, '2026-01-01', '2026-01-01')",
            ]])['body']);
            $t->assertSame([$complete, $complete], [str_contains($body, '/services/T0/B0/token'), str_contains($body, 'private.person')], $role);
            $t->assertTrue(str_contains($body, 'hooks.slack.com') && str_contains($body, '@example.org') && !str_contains($body, 'signing-secret'), $role);
        }
    });
};
