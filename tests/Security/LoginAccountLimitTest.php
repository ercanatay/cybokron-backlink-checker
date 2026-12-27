<?php

declare(strict_types=1);

use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    // Used attempts for the account in the current 15-minute window.
    $used = static function (int $hits, string $email): string {
        if (900 - time() % 900 < 3) {
            sleep(3);
        }

        return "INSERT INTO rate_limits(key, window_started_at, hit_count) VALUES ('login-account:" . hash('sha256', $email) . "', '" . gmdate('c', time() - time() % 900) . "', {$hits})";
    };
    $attempt = static fn (string $path, string $email, string $password, array $sql, string $query = 'SELECT 1'): array => $request($path, [
        'method' => 'POST',
        'post' => ['email' => $email, 'password' => $password, 'scopes' => 'scans:read'],
        'server' => ['REMOTE_ADDR' => '8.8.8.8'],
        'env' => ['BOOTSTRAP_ADMIN_EMAIL' => TestServer::EMAIL, 'BOOTSTRAP_ADMIN_PASSWORD' => TestServer::PASSWORD],
        'sql' => $sql,
        'query' => $query,
    ]);
    $counter = "SELECT hit_count FROM rate_limits WHERE key LIKE 'login-account:%'";

    $t->test('attempts on one account are limited across addresses', static function () use ($t, $attempt, $used, $counter): void {
        foreach (['/login', '/api/v1/auth/login'] as $path) {
            foreach ([TestServer::EMAIL, 'nobody@example.com'] as $email) {
                $t->assertSame(401, $attempt($path, $email, 'wrong', [$used(29, $email)])['status'], $path . ' ' . $email);
                $t->assertSame(429, $attempt($path, ' ' . strtoupper($email), 'wrong', [$used(30, $email)])['status'], $path . ' ' . $email . ', known or not');
            }
            $t->assertSame(429, $attempt($path, TestServer::EMAIL, TestServer::PASSWORD, [$used(30, TestServer::EMAIL)])['status'], 'even the right password');
            $t->assertSame(401, $attempt($path, 'nobody@example.com', 'wrong', [$used(30, TestServer::EMAIL)])['status'], 'another account');
        }

        $t->assertSame([['hit_count' => 6]], $attempt('/login', TestServer::EMAIL, 'wrong', [$used(5, TestServer::EMAIL)], $counter)['rows']);
        $t->assertSame([['hit_count' => 5]], $attempt('/login', TestServer::EMAIL, TestServer::PASSWORD, [$used(5, TestServer::EMAIL)], $counter)['rows'], 'a right password does not count');
        $blocked = $attempt('/login', TestServer::EMAIL, 'wrong', [$used(30, TestServer::EMAIL)], 'SELECT action, target_id FROM audit_logs');
        $t->assertSame([['action' => 'rate_limit.exceeded', 'target_id' => '1']], $blocked['rows']);
    });

    $t->test('the owner still gets in from a known address', static function () use ($t, $attempt, $used): void {
        $login = static fn (string $action, int $userId, string $ip, int $days): string => "INSERT INTO audit_logs(user_id, action, ip_address, created_at) VALUES ({$userId}, '{$action}', '{$ip}', '" . gmdate('c', time() - $days * 86400) . "')";
        $other = "INSERT INTO users(id, email, password_hash, display_name, created_at, updated_at) VALUES (2, 'b@example.com', 'x', 'B', '2026-01-01', '2026-01-01')";
        $try = static fn (string $entry, string $password = TestServer::PASSWORD): int => $attempt('/login', TestServer::EMAIL, $password, [$used(30, TestServer::EMAIL), $other, $entry])['status'];
        $t->assertSame(302, $try($login('auth.login', 1, '8.8.8.8', 29)));
        $t->assertSame(401, $try($login('auth.login', 1, '8.8.8.8', 29), 'wrong'));
        foreach (['too old' => $login('auth.login', 1, '8.8.8.8', 31), 'another address' => $login('auth.login', 1, '9.9.9.9', 1), 'another account' => $login('auth.login', 2, '8.8.8.8', 1), 'no login' => $login('auth.logout', 1, '8.8.8.8', 1)] as $name => $entry) {
            $t->assertSame(429, $try($entry), $name);
        }
    });
};
