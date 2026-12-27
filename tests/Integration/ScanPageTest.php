<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $user = static fn (string $locale = 'en-US'): array => [
        'user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'Ada', 'locale' => $locale, 'roles' => []],
    ];
    $project = static fn (string $role = 'viewer'): array => [
        "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'Acme <Inc.>', 'www.example.com', 1, '2026-01-01', '2026-01-01')",
        "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (7, 1, '{$role}', '2026-01-01')",
    ];
    $scan = static fn (int $id, string $status, int $total, int $processed, ?string $error = null): string => 'INSERT INTO scans(id, project_id, requested_by, status, provider, root_domain, total_targets, processed_targets, correlation_id, error_summary, created_at, updated_at, finished_at) '
        . "VALUES ({$id}, 7, 1, '{$status}', 'moz', 'www.example.com', {$total}, {$processed}, 'c', " . ($error === null ? 'NULL' : "'{$error}'") . ", '2026-12-13T09:20:00+00:00', '2026-01-01', "
        . (in_array($status, ['queued', 'running'], true) ? 'NULL' : "'2026-12-13T09:34:00+00:00'") . ')';
    $result = static function (int $scanId, string $host, array $values = []): array {
        $row = $values + [
            'final_url' => "https://{$host}/", 'http_status' => 200, 'fetch_status' => 'ok', 'robots_noindex' => 0, 'x_robots_noindex' => 0, 'backlink_found' => 0,
            'best_link_type' => 'none', 'anchor_text' => null, 'domain_authority' => null, 'page_authority' => null, 'error_message' => null,
        ];
        $sql = static fn (mixed $value): string => $value === null ? 'NULL' : (is_string($value) ? "'{$value}'" : (string) $value);

        return [
            "INSERT INTO scan_targets(scan_id, url, normalized_url, status, created_at, updated_at) VALUES ({$scanId}, 'u', 'u', 'completed', '2026-01-01', '2026-01-01')",
            "INSERT INTO scan_results(scan_id, target_id, source_url, source_domain, fetched_at, created_at, " . implode(', ', array_keys($row)) . ") "
                . "VALUES ({$scanId}, (SELECT MAX(id) FROM scan_targets), 'https://{$host}/page?a=1&b=2', '{$host}', '2026-01-01', '2026-01-01', " . implode(', ', array_map($sql, $row)) . ')',
        ];
    };
    $check = static function (array $response, array $expected, array $unexpected = [], string $case = '') use ($t): void {
        $t->assertSame(200, $response['status'], $case);
        foreach ($expected as $text) {
            $t->assertTrue(str_contains($response['body'], $text), $case . ' missing: ' . $text);
        }
        foreach ($unexpected as $text) {
            $t->assertTrue(!str_contains($response['body'], $text), $case . ' unexpected: ' . $text);
        }
        $t->assertSame(1, substr_count($response['body'], '<h1'), 'one h1');
        preg_match_all('/ id="([^"]+)"/', $response['body'], $ids);
        $t->assertSame(array_unique($ids[1]), $ids[1], 'unique ids');
    };
    $hosts = static function (array $response): array {
        preg_match_all('~<td class="full lead".*?<span class="break" dir="ltr">(.*?)</span>~s', $response['body'], $matches);

        return array_map('strip_tags', $matches[1]);
    };

    $t->test('cancel form and its dialog exist only for queued and running scans', static function () use ($t, $request, $check, $user, $project, $scan): void {
        foreach (['queued' => true, 'running' => true, 'completed' => false, 'failed' => false, 'cancelled' => false] as $status => $canCancel) {
            $viewer = $request('/scans/5', ['session' => $user(), 'sql' => [...$project('viewer'), $scan(5, $status, 40, 12)]]);
            $check($viewer, [], ['/cancel"', 'data-confirm="', '<dialog'], 'viewer ' . $status);

            $response = $request('/scans/5', ['session' => $user(), 'sql' => [...$project('editor'), $scan(5, $status, 40, 12)]]);
            $parts = [
                '<form method="post" action="/scans/5/cancel" id="scan-cancel">',
                'data-confirm="cancel-confirm"',
                '<dialog class="dialog" id="cancel-confirm"',
                'form="scan-cancel" class="btn danger solid"',
                '12 of 40 targets are done',
            ];
            $check($response, $canCancel ? $parts : [], $canCancel ? [] : ['/cancel"', 'data-confirm="', '<dialog'], $status);
            if ($canCancel) {
                preg_match('~<form method="post" action="/scans/5/cancel".*?</form>~s', $response['body'], $form);
                $t->assertTrue(str_contains($form[0], 'name="_csrf"') && str_contains($form[0], '<button type="submit"'), 'works without the dialog');
            }
        }
    });

    $t->test('cancelling needs an editor and never changes a finished scan', static function () use ($t, $request, $check, $user, $project, $scan): void {
        foreach (['queued' => 'cancelled', 'running' => 'cancelled', 'completed' => 'completed', 'failed' => 'failed'] as $status => $after) {
            $response = $request('/scans/5/cancel', ['method' => 'POST', 'session' => $user(), 'sql' => [...$project('editor'), $scan(5, $status, 40, 12)], 'query' => 'SELECT status FROM scans']);
            $t->assertSame(302, $response['status'], $status);
            $t->assertSame([['status' => $after]], $response['rows'], $status);
        }
        $page = $request('/scans/5', ['session' => $response['session'], 'sql' => [...$project('editor'), $scan(5, 'cancelled', 40, 12)]]);
        $check($page, ['<div class="flash success" role="status">', 'Scan cancelled']);

        $viewer = $request('/scans/5/cancel', ['method' => 'POST', 'session' => $user(), 'sql' => [...$project('viewer'), $scan(5, 'running', 40, 12)], 'query' => 'SELECT status FROM scans']);
        $t->assertSame([403, [['status' => 'running']]], [$viewer['status'], $viewer['rows']], 'viewer');

        $noToken = $request('/scans/5/cancel', ['method' => 'POST', 'csrf' => false, 'session' => $user(), 'sql' => [...$project('editor'), $scan(5, 'running', 40, 12)], 'query' => 'SELECT status FROM scans']);
        $t->assertSame(400, $noToken['status']);
        $t->assertSame([['status' => 'running']], $noToken['rows']);
    });

    $t->test('trend needs a previous scan and at least one saved result', static function () use ($request, $check, $user, $project, $scan, $result): void {
        $previous = [$scan(4, 'completed', 2, 2), ...$result(4, 'a.example', ['backlink_found' => 1, 'domain_authority' => 50]), ...$result(4, 'b.example', ['domain_authority' => 40.0])];
        $current = $result(5, 'a.example', ['backlink_found' => 1, 'domain_authority' => 43.6]);
        $title = 'Trend vs previous scan';
        $page = static fn (array $sql, string $locale = 'en-US'): array => $request('/scans/5', ['session' => $user($locale), 'sql' => [...$project(), ...$sql]]);

        $check($page([$scan(5, 'completed', 1, 1), ...$current]), [], [$title], 'first scan');
        $check($page([$scan(4, 'failed', 1, 1), ...$result(4, 'a.example'), $scan(5, 'completed', 1, 1), ...$current]), [], [$title], 'previous scan failed');
        foreach (['queued', 'running', 'failed', 'cancelled'] as $status) {
            $check($page([...$previous, $scan(5, $status, 9, 0)]), [], [$title, 'class="delta'], $status . ' without results');
        }
        $check($page([...$previous, $scan(5, 'running', 9, 1), ...$current]), [
            $title,
            '<a href="/scans/4"><span dir="ltr">#4</span></a>',
            '<span class="delta"><span dir="ltr">0</span></span>',
            '<span class="delta down"><svg',
            '<span dir="ltr">−1.4</span>',
        ], ['class="delta up"'], 'running with results');
        $check(
            $page([...$previous, $scan(5, 'completed', 2, 2), ...$result(5, 'a.example', ['backlink_found' => 1, 'domain_authority' => 47.5]), ...$result(5, 'b.example', ['backlink_found' => 1])], 'de-DE'),
            ['<span dir="ltr">+1</span>', '<span dir="ltr">+2,5</span>'],
            ['class="delta down"'],
            'more of both'
        );
    });

    $t->test('filters in use are plain links that remove one filter each', static function () use ($t, $request, $check, $hosts, $user, $project, $scan, $result): void {
        $sql = [
            ...$project(),
            $scan(5, 'completed', 4, 4),
            ...$result(5, 'one.example', ['fetch_status' => 'fetch_error', 'domain_authority' => 10]),
            ...$result(5, 'two.example', ['best_link_type' => 'ugc', 'domain_authority' => 30, 'anchor_text' => 'x & "y"']),
            ...$result(5, 'three.example', ['best_link_type' => 'ugc', 'domain_authority' => 20]),
        ];
        $page = static fn (string $query): array => $request('/scans/5' . $query, ['session' => $user(), 'sql' => $sql]);
        $links = static function (array $response): array {
            if (preg_match('~<div class="active">.*?</div>~s', $response['body'], $block) !== 1) {
                return [];
            }
            preg_match_all('~<a href="([^"]*)"~', $block[0], $matches);

            return array_map(static fn (string $href): string => html_entity_decode($href, ENT_QUOTES), $matches[1]);
        };

        $all = $page('');
        $t->assertSame(['three.example', 'two.example', 'one.example'], $hosts($all));
        $t->assertSame([], $links($all));
        // What the form sends when nothing is chosen, and values that filter nothing.
        foreach (['?status=&link_type=&search=&sort=id_desc', '?search=+', '?search=0', '?status[]=ok&search[a]=b&sort[]=x'] as $query) {
            $response = $page($query);
            $t->assertSame([], $links($response), $query);
            $t->assertSame(3, count($hosts($response)), $query);
        }

        // Sorting is no filter, but the links keep it.
        $sorted = $page('?sort=da_asc');
        $t->assertSame([], $links($sorted));
        $t->assertSame(['one.example', 'three.example', 'two.example'], $hosts($sorted));
        $check($sorted, ['<option value="da_asc" selected>DA, low to high</option>'], ['value="id_desc" selected']);

        $filtered = $page('?status=ok&link_type=ugc&search=' . rawurlencode('x & "y"') . '&sort=da_desc');
        $t->assertSame(['two.example'], $hosts($filtered));
        $check($filtered, [
            '<option value="ok" selected>',
            '<option value="ugc" selected>',
            'name="search" type="search" value="x &amp; &quot;y&quot;" dir="auto"',
            '<bdi class="break">x &amp; &quot;y&quot;</bdi>',
            'Clear filters</a>',
        ]);
        $hrefs = $links($filtered);
        $t->assertSame([
            '/scans/5?sort=da_desc&link_type=ugc&search=x+%26+%22y%22',
            '/scans/5?sort=da_desc&status=ok&search=x+%26+%22y%22',
            '/scans/5?sort=da_desc&status=ok&link_type=ugc',
            '/scans/5?sort=da_desc',
        ], $hrefs);
        $t->assertSame(['two.example', 'three.example'], $hosts($page(substr($hrefs[2], strlen('/scans/5')))), 'the link works');

        $none = $page('?status=parse_error&search=%3Cscript%3E');
        $check($none, ['No results to display.', 'No target matches these filters.', '&lt;script&gt;'], ['<table', 'Scroll the table', '<bdi class="break"><script>']);
        $check($page('?status=404'), ['<bdi class="break">404</bdi>', 'No target matches these filters.']);
    });

    $t->test('filter form offers fixed choices and needs no token', static function () use ($t, $request, $user, $project, $scan): void {
        $body = $request('/scans/5', ['session' => $user(), 'sql' => [...$project(), $scan(5, 'queued', 4, 0)]])['body'];
        $t->assertSame(1, preg_match('~<form method="get">.*?</form>~s', $body, $form));
        $t->assertTrue(!str_contains($form[0], '_csrf'));
        $values = static function (string $name) use ($form): array {
            preg_match('~<select id="[^"]+" name="' . $name . '">.*?</select>~s', $form[0], $select);
            preg_match_all('~<option value="([^"]*)"~', $select[0], $matches);

            return $matches[1];
        };
        $t->assertSame(['', 'ok', 'fetch_error', 'empty_body', 'parse_error'], $values('status'));
        $t->assertSame(['', 'dofollow', 'nofollow', 'ugc', 'sponsored', 'none'], $values('link_type'));
        $t->assertSame(['id_desc', 'da_desc', 'da_asc', 'status_asc'], $values('sort'));
    });

    $t->test('empty result list says why', static function () use ($request, $check, $user, $project, $scan): void {
        $texts = ['queued' => 'waiting in the queue', 'stopped' => 'stopped before it saved any result', 'filtered' => 'No target matches these filters.'];
        $cases = [
            ['queued', 0, '', 'queued'],
            ['queued', 0, '?status=ok', 'queued'],
            ['running', 0, '', null],
            ['failed', 0, '', 'stopped'],
            ['cancelled', 0, '?status=ok', 'stopped'],
            ['failed', 3, '?status=ok', 'filtered'],
            ['completed', 9, '?search=nothing', 'filtered'],
        ];
        foreach ($cases as [$status, $processed, $query, $expected]) {
            $response = $request('/scans/5' . $query, ['session' => $user(), 'sql' => [...$project(), $scan(5, $status, 9, $processed)]]);
            $check($response, ['No results to display.', ...array_values(array_intersect_key($texts, [$expected => 1]))], array_values(array_diff_key($texts, [$expected => 1])), $status . $query);
        }
    });

    $t->test('failed scan shows its reason, other states do not', static function () use ($request, $check, $user, $project, $scan): void {
        $failed = $request('/scans/5', ['session' => $user(), 'sql' => [...$project(), $scan(5, 'failed', 9, 0, 'Bad <response>')]]);
        $check($failed, ['<div class="flash error" role="alert">', 'The scan stopped before it finished.', '<p class="mono break" dir="ltr">Bad &lt;response&gt;</p>', 'class="stopped"']);
        $check($request('/scans/5', ['session' => $user(), 'sql' => [...$project(), $scan(5, 'failed', 9, 0)]]), ['The scan stopped before it finished.'], ['mono break" dir="ltr"></p>']);
        $check($request('/scans/5', ['session' => $user(), 'sql' => [...$project(), $scan(5, 'completed', 9, 9, 'old')]]), [], ['class="flash']);
    });

    $t->test('scan page shows its records escaped and in readable form', static function () use ($t, $request, $check, $user, $project, $scan, $result): void {
        $sql = [
            ...$project(),
            $scan(5, 'completed', 2, 2),
            ...$result(5, 'dir.example', [
                'final_url' => 'https://dir.example/a?b=<c>', 'robots_noindex' => 1, 'backlink_found' => 1, 'best_link_type' => 'sponsored',
                'anchor_text' => 'see <b>acme.example', 'domain_authority' => 71.0, 'page_authority' => 58.4,
            ]),
            ...$result(5, 'slow.example', ['final_url' => null, 'http_status' => 0, 'fetch_status' => 'fetch_error', 'error_message' => 'Timed <out>']),
            ...$result(5, 'old.example', ['http_status' => 404, 'domain_authority' => 0]),
        ];
        $response = $request('/scans/5', ['session' => $user(), 'sql' => $sql]);
        $check($response, [
            '<title>Scan details #5 - Cybokron Backlink Checker</title>',
            '<a href="/projects/7"><bdi>Acme &lt;Inc.&gt;</bdi></a>',
            '<span aria-current="page"><bdi>#5</bdi></span>',
            '<h1>Scan details <span dir="ltr">#5</span></h1>',
            'www<wbr>.example<wbr>.com',
            'action="/logout"',
            '<span class="badge completed">',
            '<time datetime="2026-12-13T09:20:00Z">',
            '<time datetime="2026-12-13T09:34:00Z">',
            '<a href="https://dir.example/page?a=1&amp;b=2" target="_blank" rel="noopener noreferrer"><span class="break" dir="ltr">dir<wbr>.example</span>',
            'https://<wbr>dir<wbr>.example/<wbr>a?<wbr>b=&lt;c&gt;',
            '<td data-label="Meta noindex"><span class="badge warn">Yes</span></td>',
            '<td data-label="X-Robots-Tag noindex">No</td>',
            '<span class="badge yes">',
            '<td data-label="Link type">Sponsored</td>',
            '<span class="break" dir="auto">see &lt;b&gt;acme<wbr>.example</span>',
            '<td class="num" data-label="Domain Authority">71</td>',
            '<td class="num" data-label="Page Authority">58.4</td>',
            '<td class="num" data-label="Domain Authority">0</td>',
            '<strong class="bad">404</strong>',
            'dir="ltr">Timed &lt;out&gt;</span>',
        ], ['<b>', '<c>', 'data-label="HTTP status">0']);
        $t->assertSame(3, substr_count($response['body'], '(opens in a new tab)'));
        $t->assertSame(1, substr_count($response['body'], '<table'), 'one table for every screen size');
        $t->assertSame(11, substr_count($response['body'], '<th scope="col"'));
        foreach (['csv', 'txt', 'xlsx', 'json'] as $format) {
            $t->assertTrue(str_contains($response['body'], '<a href="/scans/5/export?format=' . $format . '">'), $format);
        }

        $check($request('/scans/5', ['session' => $user('tr-TR'), 'sql' => $sql]), ['Tamamlandı</span>', 'data-label="Page Authority">58,4</td>'], ['Newest', 'Completed']);
    });

    $t->test('the link icon is part of the line in every browser', static function () use ($t, $request, $user, $project, $scan, $result): void {
        // Firefox and WebKit put an absolute icon on top of the text in right-to-left pages. The word joiner keeps it on the line in WebKit.
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/bc.css');
        preg_match_all('/\.results td\.lead svg\.i\{([^}]*)\}/', $css, $rules);
        $t->assertTrue($rules[1] !== [] && !str_contains(implode(';', $rules[1]), 'position'), implode(' | ', $rules[1]));
        $t->assertTrue(str_contains($rules[1][0], 'margin-inline:6px -22px') && str_contains($css, '.results td.lead a{display:inline;padding-inline-end:22px;'));

        $page = $request('/scans/5', ['session' => $user('ar-SA'), 'sql' => [...$project('viewer'), $scan(5, 'completed', 1, 1), ...$result(5, 'one.example')]]);
        $t->assertSame(1, preg_match('~<span class="break" dir="ltr">[^\n]*</span>&NoBreak;<svg class="i flip"~', $page['body']));
    });

    $t->test('scan pages stay closed to other users', static function () use ($t, $request, $user, $project, $scan): void {
        $closed = [$project()[0], $scan(5, 'running', 4, 0)];
        foreach ([['/scans/5', 'GET'], ['/scans/5/export?format=csv', 'GET'], ['/scans/5/cancel', 'POST']] as [$path, $method]) {
            $response = $request($path, ['method' => $method, 'session' => $user(), 'sql' => $closed, 'query' => 'SELECT status FROM scans']);
            $t->assertSame(404, $response['status'], $path);
            $t->assertSame([['status' => 'running']], $response['rows'], $path);
        }
        $t->assertSame(404, $request('/scans/99', ['session' => $user()])['status']);
    });
};
