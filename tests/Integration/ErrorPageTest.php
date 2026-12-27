<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);
    $user = static fn (array $roles, string $locale = 'en-US'): array => [
        'user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => $locale, 'roles' => $roles],
    ];

    $request = require $root . '/tests/Support/isolated_request.php';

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
        $response = $request('/login', ['method' => 'POST', 'csrf' => false, 'session' => ['_csrf_token' => 'expected'], 'server' => ['HTTP_X_CORRELATION_ID' => 'ref-1']]);
        $t->assertSame(400, $response['status']);
        $contains(
            $response,
            ['Error 400: </span>Security token mismatch</h1>', 'Reference for support', 'ref-1']
        );
        $t->assertTrue(str_contains($response['log'], 'csrf_rejected') && str_contains($response['log'], '"ref-1"'), 'reference can be found in the log');
        $t->assertSame('ref-1', $response['headers']['x-correlation-id']);

        // A caller cannot put anything else into the page, the log and the headers.
        foreach (['ref-1"><script>x</script>', "ref\n1", 'ref 1', str_repeat('a', 65), ''] as $reference) {
            $response = $request('/login', ['method' => 'POST', 'csrf' => false, 'session' => ['_csrf_token' => 'expected'], 'server' => ['HTTP_X_CORRELATION_ID' => $reference]]);
            $id = $response['headers']['x-correlation-id'];
            $t->assertSame(1, preg_match('/^[0-9a-f-]{36}$/D', $id));
            $contains($response, [$id], ['<script>x', 'ref-1', str_repeat('a', 65)]);
        }
    });

    $t->test('a reference with invalid UTF-8 still produces a log entry', static function () use ($t): void {
        $file = sys_get_temp_dir() . '/backlink_checker_log_' . uniqid('', true);
        (new BacklinkChecker\Logging\JsonLogger($file))->warning('csrf_rejected', ['correlation_id' => "ref\xff"]);
        $entry = json_decode((string) file_get_contents($file), true);
        unlink($file);
        $t->assertSame(['csrf_rejected', "ref\u{FFFD}"], [$entry['message'], $entry['context']['correlation_id']]);
    });

    $t->test('form without a token is rejected when the session has none', static function () use ($t, $request, $contains, $user): void {
        $forms = [
            ['/login', ['email' => 'admin@example.com', 'password' => (string) getenv('BOOTSTRAP_ADMIN_PASSWORD')], []],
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
        $options = ['templates' => ['login.php' => '<?php throw new LogicException("<b>Mars</b>");']];

        $response = $request('/login', $options);
        $t->assertSame(500, $response['status']);
        $contains($response, ['Error 500: </span>Something went wrong</h1>', 'Unexpected server error.', 'Reference for support'], ['Mars']);

        $response = $request('/login', $options + ['env' => ['APP_DEBUG' => 'true']]);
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
            $response = $request($path, $options + ['errorTemplate' => $template, 'server' => ['HTTP_X_CORRELATION_ID' => 'ref-2'], 'sql' => ['ALTER TABLE projects RENAME TO projects_gone']]);
            $t->assertSame(500, $response['status'], $path);
            $contains($response, ['<h1>500 Internal Server Error</h1>', 'ref-2'], ['half page', 'secret detail', 'no such table']);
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
