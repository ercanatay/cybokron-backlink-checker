<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Http\TrustedProxies;
use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $trust = static fn (string $proxies = '127.0.0.1,::1,10.0.0.0/8,fd00::/8'): array => ['APP_TRUST_PROXY_HEADERS' => 'true', 'TRUSTED_PROXIES' => $proxies];

    $t->test('forwarded headers count only from a trusted proxy', static function () use ($t, $trust): void {
        $apply = static function (array $config, string $peer, ?string $for, ?string $proto = null, array $server = []): array {
            $result = (new TrustedProxies(new Config($config)))->apply($server + array_filter(['REMOTE_ADDR' => $peer, 'HTTP_X_FORWARDED_FOR' => $for, 'HTTP_X_FORWARDED_PROTO' => $proto], is_string(...)));

            return [$result['REMOTE_ADDR'], $result['HTTPS'] ?? null];
        };
        $off = ['TRUSTED_PROXIES' => '127.0.0.1'];
        $cases = [
            'setting is off' => [$off, '127.0.0.1', '8.8.8.8', 'https', ['127.0.0.1', null]],
            'visitor without a proxy' => [$trust(), '8.8.4.4', '8.8.8.8', 'https', ['8.8.4.4', null]],
            'proxy' => [$trust(), '127.0.0.1', '8.8.8.8', 'https', ['8.8.8.8', 'on']],
            'IPv6 proxy and visitor' => [$trust(), 'fd12::1', '2001:4860::8', 'HTTPS', ['2001:4860::8', 'on']],
            'two proxies' => [$trust(), '10.1.2.3', '8.8.8.8, 10.9.9.9', 'http', ['8.8.8.8', 'off']],
            'forged entry on the left' => [$trust(), '10.1.2.3', '1.2.3.4, 8.8.8.8', 'https', ['8.8.8.8', 'on']],
            'forged protocol on the left' => [$trust(), '10.1.2.3', '8.8.8.8', 'https, http', ['8.8.8.8', 'off']],
            'no header' => [$trust(), '10.1.2.3', null, null, ['10.1.2.3', null]],
            'nonsense' => [$trust(), '10.1.2.3', '8.8.8.8, unknown', 'javascript', ['10.1.2.3', null]],
            'only proxies' => [$trust(), '10.1.2.3', '10.0.0.5, 10.0.0.6', null, ['10.0.0.5', null]],
            'broken list' => [$trust('10.0.0.0/99, example.com, 10.1.2.3/x, /8'), '10.1.2.3', '8.8.8.8', 'https', ['10.1.2.3', null]],
            'empty list' => [$trust(''), '127.0.0.1', '8.8.8.8', 'https', ['127.0.0.1', null]],
        ];
        foreach ($cases as $name => [$config, $peer, $for, $proto, $expected]) {
            $t->assertSame($expected, $apply($config, $peer, $for, $proto), $name);
        }
    });

    $t->test('visitors behind the proxy have a login limit of their own', static function () use ($t, $request, $trust): void {
        $login = static fn (string $peer, array $env): array => $request('/login', [
            'method' => 'POST',
            'post' => ['email' => 'nobody@example.com', 'password' => 'wrong'],
            'server' => ['REMOTE_ADDR' => $peer, 'HTTP_X_FORWARDED_FOR' => '8.8.8.8'],
            'env' => $env,
            'query' => "SELECT key FROM rate_limits WHERE key LIKE 'login:%'",
        ])['rows'];
        $t->assertSame([['key' => 'login:8.8.8.8']], $login('127.0.0.1', $trust()));
        $t->assertSame([['key' => 'login:9.9.9.9']], $login('9.9.9.9', $trust()), 'a visitor cannot choose an address');
        $t->assertSame([['key' => 'login:127.0.0.1']], $login('127.0.0.1', []), 'off by default');
    });

    $t->test('the HTTPS redirect ends behind a proxy and never follows a forged host', static function () use ($t, $request, $trust): void {
        $get = static fn (array $server, array $env): array => $request('/login', ['server' => $server, 'env' => $env + ['SECURITY_FORCE_HTTPS' => 'true', 'APP_URL' => 'http://links.example:8080']]);
        $evil = ['HTTP_HOST' => 'evil.example'];

        $redirect = $get($evil, []);
        $t->assertSame([301, 'https://links.example/login'], [$redirect['status'], $redirect['headers']['location'] ?? null]);
        $t->assertSame('https://links.example:8443/login', $get($evil, ['APP_URL' => 'https://links.example:8443'])['headers']['location'] ?? null);
        $t->assertSame('https://other.example/login', $get(['HTTP_HOST' => 'Other.example:80'], ['APP_ALLOWED_HOSTS' => 'other.example'])['headers']['location'] ?? null);

        $forwarded = ['HTTP_HOST' => 'links.example', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        $t->assertSame(200, $get($forwarded, $trust())['status'], 'no redirect loop');
        $t->assertSame(301, $get($forwarded, [])['status'], 'the header alone proves nothing');
        foreach (['on', '1'] as $https) {
            $t->assertSame(200, $get(['HTTPS' => $https], [])['status']);
        }
    });

    $t->test('only configured host names are answered', static function () use ($t, $request): void {
        $status = static fn (string $host, string $allowed): int => $request('/login', ['server' => ['HTTP_HOST' => $host], 'env' => ['APP_ALLOWED_HOSTS' => $allowed, 'APP_URL' => 'https://links.example']])['status'];
        foreach (['links.example', 'LINKS.example:443', 'links.example.', 'second.example'] as $host) {
            $t->assertSame(200, $status($host, 'second.example, third.example'), $host);
        }
        foreach (['evil.example', 'links.example.evil.example', ''] as $host) {
            $t->assertSame(400, $status($host, 'second.example'), $host);
        }
        $t->assertSame(200, $status('anything.example', ''), 'not restricted without the setting');

        $refused = $request('/login', ['server' => ['HTTP_HOST' => 'evil.example"><b>'], 'env' => ['APP_ALLOWED_HOSTS' => 'a.example']]);
        $t->assertTrue(!str_contains($refused['body'], 'evil') && str_contains($refused['log'], 'host_rejected'));
        $t->assertTrue(isset($refused['headers']['content-security-policy']));
    });

    $t->test('HTTPS responses carry HSTS, all responses the other security headers', static function () use ($t, $request, $trust): void {
        $https = ['HTTPS' => 'on', 'HTTP_HOST' => 'links.example'];
        $admin = ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => ['admin']]];
        $cases = [
            ['/login', []],
            ['/dashboard', ['session' => $admin]],
            ['/dashboard', []],
            ['/nope', []],
            ['/login', ['method' => 'POST', 'csrf' => false]],
            ['/api/v1/scans/1', []],
            ['/api/v1/unknown', []],
            ['/health', []],
            ['/login', ['env' => ['APP_ALLOWED_HOSTS' => 'x.example', 'APP_URL' => 'https://x.example']]],
        ];
        foreach ($cases as [$path, $options]) {
            $headers = $request($path, $options + ['server' => $https])['headers'];
            $t->assertSame('max-age=31536000', $headers['strict-transport-security'] ?? null, $path);
            foreach (['x-frame-options', 'x-content-type-options', 'referrer-policy', 'permissions-policy', 'content-security-policy', 'x-correlation-id'] as $name) {
                $t->assertTrue(($headers[$name] ?? '') !== '', $path . ' ' . $name);
            }
        }

        $hsts = static fn (array $server, array $env = []): ?string => $request('/login', ['server' => $server, 'env' => $env])['headers']['strict-transport-security'] ?? null;
        $t->assertSame(null, $hsts(['HTTP_HOST' => 'links.example']), 'plain HTTP');
        $t->assertSame(null, $hsts(['HTTPS' => 'on', 'HTTP_HOST' => 'localhost:8443']), 'localhost');
        $t->assertSame('max-age=0', $hsts($https, ['SECURITY_HSTS_SECONDS' => '0']), 'browsers forget the rule');
        $t->assertSame('max-age=31536000', $hsts(['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_HOST' => 'links.example'], $trust()));
        $t->assertSame(null, $hsts(['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_HOST' => 'links.example']));
    });

    $t->test('the session cookie is secure behind a proxy with HTTPS', static function () use ($t, $trust): void {
        $server = new TestServer($trust());
        $t->assertTrue(str_contains(strtolower($server->request('/login', null, ['X-Forwarded-Proto: https'])['headers']['set-cookie'] ?? ''), '; secure'));
        $server = new TestServer();
        $t->assertTrue(!str_contains(strtolower($server->request('/login', null, ['X-Forwarded-Proto: https'])['headers']['set-cookie'] ?? 'secure'), '; secure'));
    });
};
