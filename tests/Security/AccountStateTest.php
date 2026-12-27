<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Exceptions\ValidationException;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Security\PasswordHasher;
use BacklinkChecker\Security\TokenService;
use BacklinkChecker\Services\AuthService;
use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';
    $session = ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => ['admin']], 'guest_locale' => 'tr-TR'];
    $json = ['Content-Type: application/json'];
    $call = static function (TestServer $server, string $path, ?array $body, ?string $token = null) use ($json): array {
        $response = $server->request('/api/v1' . $path, $body === null ? null : (string) json_encode($body), $token === null ? $json : [...$json, 'Authorization: Bearer ' . $token]);

        return [$response['status'], json_decode($response['body'], true)];
    };
    $newToken = static fn (TestServer $server, array $scopes): array => $call($server, '/auth/login', ['email' => TestServer::EMAIL, 'password' => TestServer::PASSWORD, 'scopes' => $scopes])[1];
    $bin = static function (TestServer $server, string $input, string ...$arguments) use ($root): array {
        $process = proc_open([PHP_BINARY, $root . '/bin/user.php', ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, ['DB_PATH' => $server->dir . '/app.sqlite', 'LOG_PATH' => $server->dir . '/app.log'] + getenv());
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    };

    $t->test('a session follows the current state of the account', static function () use ($t, $request, $session): void {
        $check = ['method' => 'POST', 'session' => $session, 'query' => 'SELECT COUNT(*) AS c FROM jobs'];
        $path = '/settings/updater/check';
        $t->assertSame([302, 1], [($ok = $request($path, $check))['status'], (int) $ok['rows'][0]['c']]);

        $noRole = $request($path, $check + ['sql' => ['DELETE FROM user_roles']]);
        $t->assertSame([403, 0], [$noRole['status'], (int) $noRole['rows'][0]['c']], 'role taken away');
        $t->assertSame([], $noRole['session']['user']['roles']);

        $old = ['signed_in_at' => time() - 120 * 60] + $session;
        foreach ([
            'deactivated' => ['sql' => ['UPDATE users SET is_active = 0']],
            'password changed' => ['sql' => ['UPDATE users SET session_version = session_version + 1']],
            'account deleted' => ['sql' => ['DELETE FROM user_roles', 'DELETE FROM users']],
            'older than SESSION_TTL_MINUTES' => ['session' => $old],
        ] as $case => $options) {
            $response = $request($path, $options + $check);
            $t->assertSame([302, 0], [$response['status'], (int) $response['rows'][0]['c']], $case);
            $t->assertTrue(!isset($response['session']['user']), $case);
            $t->assertSame(302, $request('/dashboard', array_diff_key($options, ['query' => 1]) + ['session' => $session])['status'], $case);
        }
        $login = $request('/login', ['session' => $session, 'sql' => ['UPDATE users SET is_active = 0']]);
        $t->assertTrue($login['status'] === 200 && str_contains($login['body'], '<html lang="tr-TR"'), 'the login page keeps the guest locale');

        $young = $request('/dashboard', ['session' => ['signed_in_at' => time() - 119 * 60] + $session]);
        $t->assertSame(200, $young['status']);
    });

    $t->test('login replaces the session and its CSRF token', static function () use ($t, $request, $root): void {
        $server = new TestServer();
        $guest = $server->csrf('/login');
        $server->login();
        $t->assertTrue($guest !== '' && $server->csrf('/dashboard') !== '' && $server->csrf('/dashboard') !== $guest);

        $script = 'require "bootstrap/autoload.php"; if ($argv[1] !== "") { $_SERVER["HTTPS"] = $argv[1]; } (new BacklinkChecker\Http\SessionManager(new BacklinkChecker\Config\Config([])))->start();'
            . ' echo json_encode([session_get_cookie_params()["secure"], session_get_cookie_params()["httponly"], ini_get("session.use_strict_mode")]);';
        foreach (['on' => true, '1' => true, 'off' => false, '' => false] as $https => $secure) {
            $output = [];
            exec(sprintf('cd %s && %s -d session.save_path=%s -r %s -- %s', escapeshellarg($root), escapeshellarg(PHP_BINARY), escapeshellarg($server->dir), escapeshellarg($script), escapeshellarg((string) $https)), $output);
            $t->assertSame([$secure, true, '1'], json_decode($output[0] ?? '', true), 'HTTPS=' . $https);
        }
    });

    $t->test('API tokens need known scopes and expire', static function () use ($t, $call): void {
        $server = new TestServer(['API_TOKEN_TTL_DAYS' => '7']);
        $login = ['email' => TestServer::EMAIL, 'password' => TestServer::PASSWORD];
        foreach ([[], ['scopes' => []], ['scopes' => ['scans:read', 'everything']]] as $scopes) {
            [$status, $body] = $call($server, '/auth/login', $login + $scopes);
            $t->assertSame([422, 'validation_error'], [$status, $body['error']['code']]);
        }
        $t->assertSame(401, $call($server, '/auth/login', ['password' => 'wrong'] + $login)[0], 'the scopes do not matter without a login');

        [$status, $token] = $call($server, '/auth/login', $login + ['scopes' => ['scans:read']]);
        $t->assertSame(201, $status);
        $t->assertTrue(abs(strtotime($token['expires_at']) - time() - 7 * 86400) < 60, (string) $token['expires_at']);
        $t->assertSame(404, $call($server, '/scans/1', null, $token['token'])[0]);
        $t->assertSame(401, $call($server, '/projects', ['name' => 'P'], $token['token'])[0]);

        $db = new Database($server->dir . '/app.sqlite');
        $db->execute("UPDATE api_tokens SET expires_at = '2026-01-01T00:00:00+00:00'");
        $t->assertSame(401, $call($server, '/scans/1', null, $token['token'])[0], 'expired');
        $t->assertSame(null, (new TokenService($db, 0))->createToken(1, 'T', ['*'])['expires_at'], '0 days: no limit');
    });

    $t->test('API tokens can be listed and revoked by their owner only', static function () use ($t, $call, $newToken): void {
        $server = new TestServer();
        $manager = $newToken($server, ['tokens:manage']);
        $reader = $newToken($server, ['scans:read']);
        $db = new Database($server->dir . '/app.sqlite');
        $db->execute("INSERT INTO users(email, password_hash, display_name, created_at, updated_at) VALUES ('b@example.com', 'x', 'B', '2026-01-01', '2026-01-01')");
        $other = (new TokenService($db))->createToken(2, 'B', ['tokens:manage']);

        [$status, $list] = $call($server, '/tokens', null, $manager['token']);
        $t->assertSame([200, [$manager['token_id'], $reader['token_id']]], [$status, array_column($list['tokens'], 'id')]);
        $t->assertSame(['scopes', 'id', 'name', 'created_at', 'last_used_at', 'expires_at'], array_keys($list['tokens'][0]), 'no hash');
        $t->assertSame(401, $call($server, '/tokens', null, $reader['token'])[0]);
        $t->assertSame(401, $call($server, '/tokens/' . $manager['token_id'] . '/revoke', [], $reader['token'])[0]);
        $t->assertSame(404, $call($server, '/tokens/' . $reader['token_id'] . '/revoke', [], $other['plain'])[0], 'token of another user');

        $t->assertSame(404, $call($server, '/scans/1', null, $reader['token'])[0]);
        $t->assertSame(200, $call($server, '/tokens/' . $reader['token_id'] . '/revoke', [], $manager['token'])[0]);
        $t->assertSame(401, $call($server, '/scans/1', null, $reader['token'])[0]);
        $t->assertSame(404, $call($server, '/tokens/' . $reader['token_id'] . '/revoke', [], $manager['token'])[0]);

        $t->assertSame(200, $call($server, '/auth/logout', [], $manager['token'])[0]);
        $t->assertSame(401, $call($server, '/auth/logout', [], $manager['token'])[0]);

        $db->execute('UPDATE users SET is_active = 0 WHERE id = 2');
        $t->assertSame(401, $call($server, '/tokens', null, $other['plain'])[0], 'deactivated owner');
    });

    $t->test('bin/user.php replaces a password and ends all access', static function () use ($t, $call, $newToken, $bin): void {
        $server = new TestServer();
        $server->login();
        $token = $newToken($server, ['*'])['token'];
        $t->assertSame([200, 404], [$server->request('/dashboard')['status'], $call($server, '/scans/1', null, $token)[0]]);

        [$code, $output] = $bin($server, "short\n", 'passwd', TestServer::EMAIL);
        $t->assertTrue($code === 1 && str_contains($output, 'shorter than 12 characters'), $output);
        $t->assertSame(1, $bin($server, "ChangeThisNow!\n", 'passwd', TestServer::EMAIL)[0]);
        $t->assertSame(200, $server->request('/dashboard')['status'], 'a refused password changes nothing');

        [$code, $output] = $bin($server, "another-long-password\n", 'passwd', TestServer::EMAIL);
        $t->assertTrue($code === 0 && !str_contains($output, 'another-long'), $output);
        $t->assertSame([302, 401], [$server->request('/dashboard')['status'], $call($server, '/scans/1', null, $token)[0]]);
        $t->assertSame(401, $call($server, '/auth/login', ['email' => TestServer::EMAIL, 'password' => TestServer::PASSWORD, 'scopes' => ['*']])[0]);
        $new = $call($server, '/auth/login', ['email' => TestServer::EMAIL, 'password' => 'another-long-password', 'scopes' => ['*']]);
        $t->assertSame(201, $new[0]);

        $t->assertTrue(str_contains($bin($server, '', 'tokens', TestServer::EMAIL)[1], '#' . $new[1]['token_id'] . '  "API Token"  *  expires 20'));
        $t->assertSame(0, $bin($server, '', 'revoke-token', TestServer::EMAIL, (string) $new[1]['token_id'])[0]);
        $t->assertSame(401, $call($server, '/scans/1', null, $new[1]['token'])[0]);

        [$code, $output] = $bin($server, '', 'deactivate', TestServer::EMAIL);
        $t->assertTrue($code === 1 && str_contains($output, 'last active administrator'), $output);
        $t->assertSame([2, 1, 2], [$bin($server, '', 'drop', 'x')[0], $bin($server, '', 'passwd', 'nobody@example.com')[0], $bin($server, '', 'passwd')[0]]);
        $t->assertTrue(str_contains($bin($server, '', 'list')[1], '#1  admin@example.com  active  admin'));
    });

    $t->test('a member can be removed, but not the last admin', static function () use ($t, $request, $session): void {
        $sql = [
            "INSERT INTO users(id, email, password_hash, display_name, created_at, updated_at) VALUES (2, 'b@example.com', 'x', 'B', '2026-01-01', '2026-01-01')",
            "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '2026-01-01', '2026-01-01')",
            "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (7, 1, 'admin', '2026-01-01'), (7, 2, 'editor', '2026-01-01')",
        ];
        $send = static fn (string $path, array $post, array $more = []): array => $request('/projects/7/members' . $path, ['method' => 'POST', 'session' => $session, 'post' => $post, 'sql' => [...$sql, ...$more], 'query' => 'SELECT user_id, role FROM project_members ORDER BY user_id']);
        $both = [['user_id' => 1, 'role' => 'admin'], ['user_id' => 2, 'role' => 'editor']];

        $t->assertSame([$both[0]], $send('/remove', ['email' => 'B@example.com'])['rows']);
        foreach ([$send('/remove', ['email' => 'a@example.com']), $send('', ['email' => 'a@example.com', 'role' => 'viewer'])] as $response) {
            $t->assertSame([$both, 'A project needs at least one admin'], [$response['rows'], $response['session']['_flash']['message']]);
        }
        $second = ["UPDATE project_members SET role = 'admin'"];
        $t->assertSame([['user_id' => 2, 'role' => 'admin']], $send('/remove', ['email' => 'a@example.com'], $second)['rows'], 'leaving is possible with another admin');
        $t->assertSame('viewer', $send('', ['email' => 'a@example.com', 'role' => 'viewer'], $second)['rows'][0]['role']);

        $page = $request('/projects/7', ['session' => $session, 'sql' => $sql])['body'];
        $t->assertSame(2, substr_count($page, 'action="/projects/7/members/remove"'));
        $viewer = $request('/projects/7', ['session' => ['user' => ['id' => 2, 'email' => 'b@example.com', 'roles' => []] + $session['user']], 'sql' => array_slice($sql, 1)])['body'];
        $t->assertTrue(str_contains($viewer, 'id="members"') && !str_contains($viewer, '/members/remove'));
    });

    $t->test('login takes the same time for an unknown account', static function () use ($t, $root): void {
        $db = new Database(sys_get_temp_dir() . '/backlink_checker_timing_' . uniqid('', true) . '.sqlite');
        (new Migrator($db, $root . '/migrations', new JsonLogger(sys_get_temp_dir() . '/backlink_checker_test.log')))->migrate();
        $auth = new AuthService($db, new PasswordHasher(), new Config(['BOOTSTRAP_ADMIN_PASSWORD' => TestServer::PASSWORD]));
        $auth->bootstrapDefaults();
        $fastest = static function (string $email) use ($auth): int {
            $times = [];
            for ($i = 0; $i < 3; $i++) {
                $start = hrtime(true);
                $auth->authenticate($email, 'wrong');
                $times[] = hrtime(true) - $start;
            }

            return min($times);
        };
        $ratio = $fastest('nobody@example.com') / $fastest(TestServer::EMAIL);
        $t->assertTrue($ratio > 0.4 && $ratio < 2.5, 'ratio ' . $ratio);

        try {
            $auth->setActive(1, false);
            $t->assertTrue(false, 'the last administrator was deactivated');
        } catch (ValidationException) {
        }
    });

    $t->test('processes that start together set up the database once', static function () use ($t, $root): void {
        $startAll = static function (string $dir) use ($t, $root): Database {
            $processes = [];
            for ($i = 0; $i < 6; $i++) {
                $processes[] = [proc_open([PHP_BINARY, $root . '/bin/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['DB_PATH' => $dir . '/app.sqlite', 'LOG_PATH' => $dir . '/app.log'] + getenv()), $pipes];
            }
            foreach ($processes as [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                $t->assertSame(0, proc_close($process), $output);
            }

            return new Database($dir . '/app.sqlite');
        };

        // A database of version 2.2.0, with an account.
        $dir = sys_get_temp_dir() . '/backlink_checker_migrate_' . uniqid('', true);
        $old = new Database($dir . '/app.sqlite');
        $old->execute('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
        $old->pdo()->exec((string) file_get_contents($root . '/migrations/001_init.sql'));
        $old->execute("INSERT INTO schema_migrations VALUES ('001_init.sql', '2026-01-01')");
        $old->execute("INSERT INTO users(email, password_hash, display_name, created_at, updated_at) VALUES ('a@example.com', 'x', 'A', '2026-01-01', '2026-01-01')");
        $db = $startAll($dir);
        $t->assertSame(1, substr_count((string) file_get_contents($dir . '/app.log'), 'migration_applied'));
        $t->assertSame([['email' => 'a@example.com', 'session_version' => 0]], $db->fetchAll('SELECT email, session_version FROM users'));

        // An existing file without accounts.
        $dir = sys_get_temp_dir() . '/backlink_checker_bootstrap_' . uniqid('', true);
        new Database($dir . '/app.sqlite');
        $db = $startAll($dir);
        $t->assertSame([1, 3, 1], array_map(static fn (string $table): int => (int) $db->fetchOne('SELECT COUNT(*) AS c FROM ' . $table)['c'], ['users', 'roles', 'user_roles']));
    });
};
