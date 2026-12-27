<?php

declare(strict_types=1);

use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $session = ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => ['admin']]];

    $t->test('HEAD has the status and the headers of GET, without the body', static function () use ($t): void {
        $server = new TestServer();
        // These differ between any two responses.
        $comparable = static fn (array $response): array => [$response['status'], array_diff_key($response['headers'], array_flip(['date', 'set-cookie', 'x-correlation-id', 'content-length']))];
        $compare = static function (string $path, int $status) use ($t, $server, $comparable): void {
            $get = $server->request($path);
            $head = $server->request($path, null, [], true);
            $t->assertSame($status, $get['status'], $path);
            $t->assertSame($comparable($get), $comparable($head), $path);
            $t->assertSame('', $head['body'], $path);
        };
        foreach (['/' => 302, '/login' => 200, '/login/' => 200, '/health' => 200, '/dashboard' => 302, '/nope' => 404, '/logout' => 404, '/api/v1/scans/1' => 401, '/api/v1/auth/login' => 404, '/assets/bc.css' => 200] as $path => $status) {
            $compare($path, $status);
        }
        $t->assertTrue(isset($server->request('/login', null, [], true)['headers']['content-security-policy']));
        $server->login();
        $compare('/', 302);
        $compare('/dashboard', 200);
        $compare('/projects/99', 404);
    });

    $t->test('HEAD sends no body from PHP and is no form submission', static function () use ($t, $request, $session): void {
        foreach (['/login' => 200, '/health' => 200, '/nope' => 404] as $path => $status) {
            $response = $request($path, ['method' => 'HEAD', 'csrf' => false, 'query' => "SELECT key FROM rate_limits WHERE key LIKE 'login%'"]);
            $t->assertSame([$status, '', []], [$response['status'], $response['body'], $response['rows']], $path);
        }
        $t->assertSame(400, $request('/login', ['method' => 'HEAD', 'server' => ['HTTP_HOST' => 'evil.example'], 'env' => ['APP_ALLOWED_HOSTS' => 'a.example']])['status']);
        $t->assertSame(301, $request('/login', ['method' => 'HEAD', 'env' => ['SECURITY_FORCE_HTTPS' => 'true']])['status']);
    });

    $t->test('HEAD does not use up what the next page shows once', static function () use ($t, $request, $session): void {
        $once = ['new_token' => 'bct_shown_once', '_flash' => ['type' => 'success', 'message' => 'Shown once']];
        $head = $request('/dashboard', ['method' => 'HEAD', 'session' => $session + $once]);
        $t->assertSame([200, $once], [$head['status'], array_intersect_key($head['session'], $once)]);
        $page = $request('/dashboard', ['session' => $head['session']]);
        $t->assertTrue(str_contains($page['body'], 'bct_shown_once') && str_contains($page['body'], 'Shown once'));
        $t->assertTrue(!isset($page['session']['new_token'], $page['session']['_flash']));
    });
};
