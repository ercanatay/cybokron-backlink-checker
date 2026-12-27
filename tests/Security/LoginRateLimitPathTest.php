<?php

declare(strict_types=1);

use BacklinkChecker\Http\Request;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';

    // Ten used attempts in the current 15-minute window, for the default limit of 10.
    $exhausted = static function (): array {
        if (900 - time() % 900 < 3) {
            sleep(3);
        }

        return [
            'env' => ['RATE_LIMIT_LOGIN_PER_15_MIN' => '10'],
            'sql' => ["INSERT INTO rate_limits(key, window_started_at, hit_count) VALUES ('login:127.0.0.1', '" . gmdate('c', time() - time() % 900) . "', 10)"],
        ];
    };
    $counters = "SELECT key, hit_count FROM rate_limits WHERE key NOT LIKE 'login-account:%' ORDER BY key";

    $t->test('every spelling of a login address shares one limit', static function () use ($t, $request, $exhausted, $counters): void {
        foreach (['/login', '/login/', '/login//', '/login/?next=1', '/api/v1/auth/login', '/api/v1/auth/login/', '/api/v1/auth/login//'] as $path) {
            $post = ['method' => 'POST', 'post' => ['email' => 'nobody@example.com', 'password' => 'wrong'], 'query' => $counters];

            $counted = $request($path, $post);
            $t->assertSame(401, $counted['status'], $path);
            $t->assertSame([['key' => 'login:127.0.0.1', 'hit_count' => 1]], $counted['rows'], $path . ' is counted once');

            $blocked = $request($path, $post + $exhausted());
            $t->assertSame(429, $blocked['status'], $path . ' is limited');
        }
    });

    $t->test('a trailing slash changes neither the CSRF check nor the role check', static function () use ($t, $request): void {
        $user = static fn (array $roles): array => ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => $roles]];
        foreach (['/settings/updater/check', '/settings/updater/check/', '/settings/updater/apply//'] as $path) {
            $t->assertSame(400, $request($path, ['method' => 'POST', 'csrf' => false, 'session' => $user(['admin'])])['status'], $path . ' needs a token');
            $t->assertSame(403, $request($path, ['method' => 'POST', 'session' => $user(['viewer'])])['status'], $path . ' needs an admin');
        }
        $t->assertSame(401, $request('/api/v1/projects/', ['method' => 'POST'])['status']);
    });

    $t->test('request path is normalized in one place', static function () use ($t): void {
        foreach (['/' => '/', '//' => '/', '' => '/', '/login' => '/login', '/login///' => '/login', '/login/?a=/b/' => '/login', '/projects/7/' => '/projects/7'] as $uri => $path) {
            $t->assertSame($path, (new Request(['REQUEST_URI' => $uri], [], [], [], ''))->path(), $uri);
        }
    });
};
