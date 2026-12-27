<?php

declare(strict_types=1);

use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Services\AuditService;
use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $root = dirname(__DIR__, 2);
    $session = ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => ['admin']]];
    $setup = [
        "INSERT INTO api_tokens(id, user_id, name, token_hash, scopes, created_at) VALUES (9, 1, 'T', '" . hash('sha256', 'bct_test') . "', '[\"*\"]', '2026-01-01')",
        "INSERT INTO users(id, email, password_hash, display_name, created_at, updated_at) VALUES (2, 'b@example.com', 'x', 'B', '2026-01-01', '2026-01-01')",
        "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '2026-01-01', '2026-01-01')",
        "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (7, 1, 'admin', '2026-01-01')",
        "INSERT INTO scans(id, project_id, requested_by, status, provider, root_domain, total_targets, correlation_id, created_at, updated_at) VALUES (5, 7, 1, 'running', 'moz', 'example.com', 1, 'c', '2026-01-01', '2026-01-01')",
        "UPDATE users SET password_hash = '" . password_hash('correct-horse-battery', PASSWORD_BCRYPT, ['cost' => 4]) . "', email = 'admin@example.com' WHERE id = 1",
    ];
    $member = "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (7, 2, 'viewer', '2026-01-01')";
    $client = ['REMOTE_ADDR' => '8.8.8.8', 'HTTP_USER_AGENT' => 'Browser ' . str_repeat('ü', 300), 'HTTP_X_CORRELATION_ID' => 'c1'];
    $send = static function (string $path, array $post, array $sql = []) use ($request, $session, $setup, $client): array {
        $isApi = str_starts_with($path, '/api/');

        return $request($path, [
            'method' => 'POST',
            'post' => $post,
            'sql' => [...$setup, ...$sql],
            'query' => 'SELECT * FROM audit_logs ORDER BY id',
            'server' => $client + ($isApi ? ['HTTP_AUTHORIZATION' => 'Bearer bct_test'] : []),
        ] + ($isApi || $path === '/login' ? [] : ['session' => $session]));
    };

    $t->test('every change leaves one entry with its origin', static function () use ($t, $send, $member): void {
        $web = ['correlation_id' => 'c1'];
        $api = ['token_id' => 9] + $web;
        $urls = 'https://example.org/a';
        $hook = ['channel' => 'webhook', 'destination' => 'https://hooks.example/services/private-path', 'secret' => 'a-private-secret-value'];
        $cases = [
            ['/projects', ['name' => 'N', 'root_domain' => 'example.com'], 'project.create', 'project', '8', $web],
            ['/projects/7/scans', ['urls' => $urls], 'scan.create', 'scan', '6', ['project_id' => 7] + $web],
            ['/scans/5/cancel', [], 'scan.cancel', 'scan', '5', $web],
            ['/projects/7/schedules', ['targets' => $urls], 'schedule.create', 'schedule', '1', ['project_id' => 7] + $web],
            ['/projects/7/notifications', $hook, 'notification.create', 'notification', '1', ['project_id' => 7, 'channel' => 'webhook', 'destination' => 'hooks.example/…'] + $web],
            ['/projects/7/members', ['email' => 'b@example.com', 'role' => 'admin'], 'project.member.upsert', 'project', '7', ['member_id' => 2, 'role' => 'admin', 'previous_role' => 'viewer'] + $web, [$member]],
            ['/projects/7/members', ['email' => 'private@example.com'], 'project.member.upsert', 'project', '7', ['member_id' => null] + $web],
            ['/projects/7/members/remove', ['email' => 'b@example.com'], 'project.member.remove', 'project', '7', ['member_id' => 2] + $web, [$member]],
            ['/api-tokens', ['name' => 'T', 'scopes' => 'scans:read'], 'token.create', 'token', '10', ['scopes' => ['scans:read']] + $web],
            ['/settings', ['locale' => 'en-US', 'retention_days' => '30', 'telemetry' => '1'], 'settings.update', 'settings', null, ['before' => ['telemetry' => false, 'retention_days' => 90], 'after' => ['telemetry' => true, 'retention_days' => 30]] + $web],
            ['/settings/updater/check', [], 'updater.check.requested', 'updater', '1', $web],
            ['/settings/updater/apply', ['commit' => 'abc'], 'updater.apply.requested', 'updater', '1', ['commit' => 'abc'] + $web],
            ['/logout', [], 'auth.logout', 'user', '1', $web],
            ['/login', ['email' => 'admin@example.com', 'password' => 'correct-horse-battery'], 'auth.login', 'user', '1', $web],
            ['/api/v1/projects', ['name' => 'N', 'root_domain' => 'example.com'], 'project.create', 'project', '8', $api],
            ['/api/v1/scans', ['project_id' => 7, 'urls' => $urls], 'scan.create', 'scan', '6', ['project_id' => 7] + $api],
            ['/api/v1/scans/5/cancel', [], 'scan.cancel', 'scan', '5', $api],
            ['/api/v1/schedules', ['project_id' => 7, 'targets' => $urls], 'schedule.create', 'schedule', '1', ['project_id' => 7] + $api],
            ['/api/v1/projects/7/members/remove', ['email' => 'b@example.com'], 'project.member.remove', 'project', '7', ['member_id' => 2] + $api, [$member]],
            ['/api/v1/tokens/9/revoke', [], 'token.revoke', 'token', '9', $api],
            ['/api/v1/webhooks/test', ['url' => 'http://127.0.0.1/private-path', 'secret' => 'a-private-secret-value'], 'webhook.test', 'webhook', null, ['destination' => '127.0.0.1/…', 'status_code' => 0] + $api],
            ['/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'correct-horse-battery', 'scopes' => 'scans:read'], 'token.create', 'token', '10', ['scopes' => ['scans:read']] + $web],
        ];
        foreach ($cases as $case) {
            [$path, $post, $action, $type, $id, $metadata] = $case;
            $response = $send($path, $post, $case[6] ?? []);
            $t->assertSame(1, count($response['rows']), $path . ' has one entry, status ' . $response['status']);
            $entry = $response['rows'][0];
            $t->assertSame([1, $action, $type, $id, $metadata], [(int) $entry['user_id'], $entry['action'], $entry['target_type'], $entry['target_id'], json_decode((string) $entry['metadata_json'], true)], $path);
            $t->assertSame(['8.8.8.8', 255], [$entry['ip_address'], preg_match_all('/./us', (string) $entry['user_agent'])], $path);
            $t->assertTrue(!str_contains((string) json_encode($entry, JSON_THROW_ON_ERROR), 'private'), $path . ' keeps secrets out');
        }

        $t->assertSame([], $send('/settings', ['locale' => 'en-US', 'retention_days' => '90'])['rows'], 'nothing changed');
        $t->assertSame([], $send('/projects/7/scans', ['urls' => ''])['rows'], 'rejected form');
    });

    $t->test('text that is no UTF-8 is recorded as well', static function () use ($t): void {
        $dir = sys_get_temp_dir() . '/backlink_checker_audit_' . uniqid('', true);
        $db = new Database($dir . '/app.sqlite');
        (new Migrator($db, dirname(__DIR__, 2) . '/migrations', new JsonLogger($dir . '/app.log')))->migrate();
        $audit = new AuditService($db);
        $audit->setRequest(new Request(['REMOTE_ADDR' => '8.8.8.8', 'HTTP_USER_AGENT' => "a\xffb"], [], [], [], ''), 'c1');
        $audit->log(null, 'x', null, null, ['value' => "a\xffb"]);
        $entry = $db->fetchOne('SELECT user_agent, metadata_json FROM audit_logs');
        $t->assertSame(["a\u{FFFD}b", "a\u{FFFD}b"], [$entry['user_agent'], json_decode($entry['metadata_json'], true)['value']]);
        $db = $audit = null;
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    });

    $t->test('exports are recorded when they are made and downloaded', static function () use ($t): void {
        $server = new TestServer();
        $server->login();
        $csrf = $server->csrf('/dashboard');
        $server->request('/projects', "_csrf={$csrf}&name=P&root_domain=example.com");
        $server->request('/projects/1/scans', "_csrf={$csrf}&urls=https://example.org/a");
        $location = $server->request('/scans/1/export?format=csv')['headers']['location'];
        $t->assertSame(200, $server->request($location)['status']);
        $rows = (new PDO('sqlite:' . $server->dir . '/app.sqlite'))->query("SELECT action, target_id, metadata_json FROM audit_logs WHERE action LIKE 'export.%' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
        $t->assertSame([['export.create', '1', 'csv'], ['export.download', '1', null]], array_map(static fn (array $row): array => [$row[0], $row[1], json_decode($row[2], true)['format'] ?? null], $rows));
    });

    $t->test('failed logins are recorded without what was typed', static function () use ($t, $send): void {
        foreach (['/login', '/api/v1/auth/login'] as $path) {
            foreach (['ADMIN@example.com ' => '1', 'typed-password' => null] as $email => $target) {
                $rows = $send($path, ['email' => $email, 'password' => 'secret-guess'])['rows'];
                $t->assertSame([['auth.login.failed', null, $target, '8.8.8.8']], array_map(static fn (array $row): array => [$row['action'], $row['user_id'], $row['target_id'], $row['ip_address']], $rows));
                $t->assertTrue(!str_contains((string) json_encode($rows, JSON_THROW_ON_ERROR), 'typed-password') && !str_contains((string) json_encode($rows), 'secret-guess'));
            }
        }
    });

    $t->test('a limit is recorded once and counts requests at the same time', static function () use ($t): void {
        if (900 - time() % 900 < 15) {
            sleep(16);
        }
        $server = new TestServer(['RATE_LIMIT_LOGIN_PER_15_MIN' => '3']);
        $body = 'email=nobody@example.com&password=wrong';
        $statuses = array_map(static fn (int $i): int => $server->request('/api/v1/auth/login', $body)['status'], range(1, 6));
        $t->assertSame([401, 401, 401, 429, 429, 429], $statuses);
        $rows = (new PDO('sqlite:' . $server->dir . '/app.sqlite'))->query('SELECT action, metadata_json FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $t->assertSame(['auth.login.failed', 'auth.login.failed', 'auth.login.failed', 'rate_limit.exceeded'], array_column($rows, 0));
        $t->assertSame('login', json_decode($rows[3][1], true)['limit']);

        // Several processes on one counter: no hit gets lost.
        $code = 'require $argv[1] . "/bootstrap/autoload.php"; $db = new BacklinkChecker\Database\Database($argv[2]); $db->pdo()->setAttribute(PDO::ATTR_TIMEOUT, 20);'
            . '$limiter = new BacklinkChecker\Http\RateLimiter($db); $ok = 0; for ($i = 0; $i < 25; $i++) { $ok += (int) $limiter->hit("race", 40, 900); } echo $ok;';
        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $process = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2), $server->dir . '/app.sqlite'], [1 => ['pipe', 'w']], $pipes);
            $processes[] = [$process, $pipes[1]];
        }
        $allowed = 0;
        foreach ($processes as [$process, $pipe]) {
            $allowed += (int) stream_get_contents($pipe);
            proc_close($process);
        }
        $t->assertSame(40, $allowed);
    });

    $t->test('command line tools leave an entry too', static function () use ($t, $root): void {
        $dir = sys_get_temp_dir() . '/backlink_checker_audit_' . uniqid('', true);
        $env = ['DB_PATH' => $dir . '/app.sqlite', 'LOG_PATH' => $dir . '/app.log', 'EXPORT_PATH' => $dir . '/exports', 'BOOTSTRAP_ADMIN_EMAIL' => TestServer::EMAIL, 'BOOTSTRAP_ADMIN_PASSWORD' => TestServer::PASSWORD] + getenv();
        $run = static function (string ...$command) use ($root, $env): void {
            $process = proc_open([PHP_BINARY, $root . '/bin/' . array_shift($command), ...$command], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
            proc_close($process);
        };
        $run('migrate.php');
        $db = new PDO('sqlite:' . $dir . '/app.sqlite');
        $db->exec("INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '2026-01-01', '2026-01-01');"
            . "INSERT INTO schedules(id, project_id, name, root_domain, targets_json, rrule, timezone, next_run_at, created_by, created_at, updated_at) VALUES (3, 7, 'S', 'example.com', '[]', 'FREQ=HOURLY', 'UTC', '2099-01-01', 1, '2026-01-01', '2026-01-01');"
            . "INSERT INTO notifications(id, project_id, event_type, channel, destination, created_by, created_at, updated_at) VALUES (4, 7, 'scan.completed', 'webhook', 'https://hooks.example/a', 1, '2026-01-01', '2026-01-01')");
        $run('user.php', 'revoke-all', TestServer::EMAIL);
        $run('user.php', 'tokens', TestServer::EMAIL);
        $run('schedule.php', 'pause', '3');
        $run('notification.php', 'rotate-secret', '4');
        $run('notification.php', 'list');
        $run('schedule.php', 'pause', '99');
        $run('cleanup.php');
        $rows = $db->query('SELECT action, target_id, metadata_json, ip_address FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $t->assertSame([['user.revoke-all', '1'], ['schedule.pause', '3'], ['notification.rotate-secret', '4'], ['retention.cleanup', null]], array_map(static fn (array $row): array => [$row[0], $row[1]], $rows));
        $t->assertSame([null, 'cli'], [$rows[0][3], json_decode($rows[0][2], true)['source']]);
        $db = null;
        array_map('unlink', glob($dir . '/*.*') ?: []);
        rmdir($dir . '/exports') && rmdir($dir);
    });
};
