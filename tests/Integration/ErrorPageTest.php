<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);
    $user = static fn (array $roles, string $locale = 'en-US'): array => [
        'user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => $locale, 'roles' => $roles],
    ];

    /**
     * @param array<string, mixed> $options method, session, post, csrf, server, sql, env, errorTemplate
     * @return array{status: int, body: string, log: string}
     */
    $request = static function (string $path, array $options = []) use ($root): array {
        $dir = sys_get_temp_dir() . '/backlink_checker_error_' . uniqid('', true);
        mkdir($dir . '/templates/partials', 0775, true);

        $appRoot = $root;
        if (isset($options['errorTemplate'])) {
            $appRoot = $dir;
            symlink($root . '/migrations', $dir . '/migrations');
            symlink($root . '/resources', $dir . '/resources');
            file_put_contents($dir . '/templates/error.php', $options['errorTemplate']);
        }

        $env = ($options['env'] ?? []) + [
            'DB_PATH' => $dir . '/app.sqlite',
            'LOG_PATH' => $dir . '/app.log',
            'APP_DEBUG' => 'false',
            'APP_DEFAULT_LOCALE' => 'en-US',
            'RATE_LIMIT_LOGIN_PER_15_MIN' => '100',
            'SECURITY_FORCE_HTTPS' => 'false',
        ];

        try {
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'session.save_path=' . $dir, $root . '/tests/Support/run_request.php'],
                [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
                $pipes,
                null,
                $env + getenv()
            );
            fwrite($pipes[0], json_encode([
                'root' => $appRoot,
                'method' => $options['method'] ?? 'GET',
                'path' => $path,
                'session' => $options['session'] ?? [],
                'post' => $options['post'] ?? [],
                'csrf' => $options['csrf'] ?? true,
                'server' => $options['server'] ?? [],
                'sql' => $options['sql'] ?? [],
            ], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
            fclose($pipes[0]);
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($process);

            $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            $result['log'] = (string) @file_get_contents($dir . '/app.log');

            return $result;
        } finally {
            @unlink($dir . '/migrations');
            @unlink($dir . '/resources');
            @unlink($dir . '/templates/error.php');
            array_map('unlink', array_filter(glob($dir . '/*') ?: [], 'is_file'));
            @rmdir($dir . '/templates/partials');
            @rmdir($dir . '/templates');
            @rmdir($dir);
        }
    };

    // One used attempt in the current 15-minute window, for a limit of 1.
    $exhaustedLimit = static function (): array {
        if (900 - time() % 900 < 3) {
            sleep(3);
        }

        return [
            'env' => ['RATE_LIMIT_LOGIN_PER_15_MIN' => '1'],
            'sql' => ["INSERT INTO rate_limits(key, window_started_at, hit_count) VALUES ('login:127.0.0.1', '" . gmdate('c', time() - time() % 900) . "', 1)"],
        ];
    };

    $contains = static function (array $response, array $expected, array $unexpected = []) use ($t): void {
        foreach ($expected as $text) {
            $t->assertTrue(str_contains($response['body'], $text), 'missing: ' . $text);
        }
        foreach ($unexpected as $text) {
            $t->assertTrue(!str_contains($response['body'], $text), 'unexpected: ' . $text);
        }
        $t->assertSame(1, substr_count($response['body'], '<h1'), 'one h1');
    };

    $t->test('unknown address shows the 404 card', static function () use ($t, $request, $contains): void {
        foreach (['/nope', '/settings'] as $path) {
            $response = $request($path);
            $t->assertSame(404, $response['status']);
            $contains($response, ['Error 404: </span>Page not found</h1>', 'Resource not found.', 'href="/dashboard" class="btn"'], ['Reference for support']);
        }
    });

    $t->test('csrf failure shows the 400 card with the correlation id', static function () use ($t, $request, $contains): void {
        $response = $request('/login', ['method' => 'POST', 'csrf' => false, 'session' => ['_csrf_token' => 'expected'], 'server' => ['HTTP_X_CORRELATION_ID' => 'ref-1"><script>x</script>']]);
        $t->assertSame(400, $response['status']);
        $contains(
            $response,
            ['Error 400: </span>Security token mismatch</h1>', 'Reference for support', 'ref-1&quot;&gt;&lt;script&gt;x&lt;/script&gt;'],
            ['<script>x']
        );
        $t->assertTrue(str_contains($response['log'], 'csrf_rejected'), 'reference can be found in the log');
    });

    $t->test('form without a token is rejected when the session has none', static function () use ($t, $request, $contains, $user): void {
        $forms = [
            ['/login', ['email' => 'admin@example.com', 'password' => 'ChangeThisNow!'], []],
            ['/projects', ['name' => 'P', 'root_domain' => 'example.com'], $user(['admin'])],
        ];
        foreach ($forms as [$path, $post, $session]) {
            foreach ([[], ['_csrf' => '']] as $token) {
                $response = $request($path, ['method' => 'POST', 'csrf' => false, 'post' => $post + $token, 'session' => $session]);
                $t->assertSame(400, $response['status'], $path);
                $contains($response, ['Error 400: </span>Security token mismatch</h1>']);
            }

            $response = $request($path, ['method' => 'POST', 'post' => $post, 'session' => $session]);
            $t->assertSame(302, $response['status'], $path . ' with a valid token');
        }
    });

    $t->test('missing permission shows the 403 card', static function () use ($t, $request, $contains, $user): void {
        $response = $request('/settings/updater/check', ['method' => 'POST', 'session' => $user(['viewer'])]);
        $t->assertSame(403, $response['status']);
        $contains($response, ['Error 403: </span>No access</h1>', 'A project admin can change your role.'], ['Reference for support']);
    });

    $t->test('login limit shows the 429 card with a sign-in link', static function () use ($t, $request, $contains, $exhaustedLimit): void {
        $response = $request('/login', ['method' => 'POST'] + $exhaustedLimit());
        $t->assertSame(429, $response['status']);
        $contains($response, ['Error 429: </span>Too many login attempts</h1>', 'href="/login" class="btn">Go to sign in'], ['href="/dashboard"', 'Reference for support']);
    });

    $t->test('database error keeps status 400 and hides its details', static function () use ($t, $request, $contains, $user): void {
        $options = ['session' => $user(['admin']), 'sql' => ['ALTER TABLE projects RENAME TO projects_gone']];
        $response = $request('/dashboard', $options);
        $t->assertSame(400, $response['status']);
        $contains(
            $response,
            ['Error 400: </span>Something went wrong</h1>', 'Unexpected server error.', 'Reference for support'],
            ['no such table', 'SQLSTATE', 'Security token mismatch']
        );
        $t->assertTrue(str_contains($response['log'], 'no such table'), 'details are logged');
    });

    $t->test('unexpected error shows details only with APP_DEBUG', static function () use ($t, $request, $contains, $user): void {
        $options = [
            'method' => 'POST',
            'session' => $user(['admin']),
            'post' => ['name' => 'S', 'timezone' => '<b>Mars</b>', 'targets' => 'https://example.org/a'],
            'sql' => [
                "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '2026-01-01', '2026-01-01')",
                "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (7, 1, 'admin', '2026-01-01')",
            ],
        ];

        $response = $request('/projects/7/schedules', $options);
        $t->assertSame(500, $response['status']);
        $contains($response, ['Error 500: </span>Something went wrong</h1>', 'Unexpected server error.', 'Reference for support'], ['Mars']);

        $response = $request('/projects/7/schedules', $options + ['env' => ['APP_DEBUG' => 'true']]);
        $t->assertSame(500, $response['status']);
        $contains($response, ['&lt;b&gt;Mars&lt;/b&gt;'], ['<b>Mars']);
    });

    $t->test('error cards use the visitor locale', static function () use ($t, $request, $contains, $user): void {
        $contains($request('/nope', ['session' => $user([], 'tr-TR')]), ['<html lang="tr-TR" dir="ltr">', 'Hata 404: ', 'Kaynak bulunamadı.']);
        $contains($request('/nope', ['session' => ['guest_locale' => 'ar-SA']]), ['<html lang="ar-SA" dir="rtl">']);
    });

    $t->test('failing error page ends in a plain 500 response', static function () use ($t, $request, $contains, $user): void {
        $template = '<?php echo "half page"; throw new RuntimeException("secret detail");';
        foreach (['/nope' => [], '/dashboard' => ['session' => $user(['admin'])]] as $path => $options) {
            $response = $request($path, $options + ['errorTemplate' => $template, 'server' => ['HTTP_X_CORRELATION_ID' => '<i>ref</i>'], 'sql' => ['ALTER TABLE projects RENAME TO projects_gone']]);
            $t->assertSame(500, $response['status'], $path);
            $contains($response, ['<h1>500 Internal Server Error</h1>', '&lt;i&gt;ref&lt;/i&gt;'], ['half page', 'secret detail', 'no such table']);
            $t->assertTrue(str_contains($response['log'], 'error_page_failed'), 'second failure is logged');
        }
    });

    $t->test('API errors do not use the error card', static function () use ($t, $request, $exhaustedLimit): void {
        $response = $request('/api/v1/projects', ['method' => 'POST', 'server' => ['HTTP_X_CORRELATION_ID' => 'c1']]);
        $t->assertSame(401, $response['status']);
        $t->assertSame('{"error":{"code":"unauthorized","message":"Unauthorized","correlation_id":"c1"}}', $response['body']);

        $response = $request('/api/v1/auth/login', ['method' => 'POST', 'server' => ['HTTP_X_CORRELATION_ID' => 'c1']] + $exhaustedLimit());
        $t->assertSame(429, $response['status']);
        $t->assertSame('{"error":{"code":"rate_limited","message":"Too many login attempts","correlation_id":"c1"}}', $response['body']);

        $response = $request('/api/v1/auth/login', ['method' => 'POST', 'post' => ['email' => 'a', 'password' => 'b'], 'sql' => ['ALTER TABLE users RENAME TO users_gone'], 'server' => ['HTTP_X_CORRELATION_ID' => 'c1']]);
        $t->assertSame(400, $response['status']);
        $t->assertSame('{"error":{"code":"runtime_error","message":"Request failed","correlation_id":"c1"}}', $response['body']);

        $response = $request('/api/v1/unknown');
        $t->assertSame([404, '<h1>Not Found</h1>'], [$response['status'], $response['body']]);
    });
};
