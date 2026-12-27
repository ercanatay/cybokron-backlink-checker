<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Exceptions\ConfigurationException;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Security\PasswordHasher;
use BacklinkChecker\Services\AuthService;
use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);
    $makeDb = static function () use ($root): Database {
        $db = new Database(sys_get_temp_dir() . '/backlink_checker_bootstrap_' . uniqid('', true) . '.sqlite');
        (new Migrator($db, $root . '/migrations', new JsonLogger(sys_get_temp_dir() . '/backlink_checker_test.log')))->migrate();

        return $db;
    };
    $users = static fn (Database $db): int => (int) $db->fetchOne('SELECT COUNT(*) AS c FROM users')['c'];

    $t->test('the first administrator needs a password of its own', static function () use ($t, $makeDb, $users): void {
        foreach ([[], ['BOOTSTRAP_ADMIN_PASSWORD' => ''], ['BOOTSTRAP_ADMIN_PASSWORD' => 'ChangeThisNow!'], ['BOOTSTRAP_ADMIN_PASSWORD' => 'short']] as $config) {
            $db = $makeDb();
            $message = null;
            try {
                (new AuthService($db, new PasswordHasher(), new Config($config)))->bootstrapDefaults();
            } catch (ConfigurationException $e) {
                $message = $e->getMessage();
            }
            $t->assertTrue(is_string($message) && str_contains($message, 'BOOTSTRAP_ADMIN_PASSWORD'), (string) json_encode($config));
            $t->assertTrue(!str_contains($message, 'ChangeThisNow!') && !str_contains($message, 'value "'), 'the message has no password');
            $t->assertSame(0, $users($db));
        }

        $db = $makeDb();
        $auth = new AuthService($db, new PasswordHasher(), new Config(['BOOTSTRAP_ADMIN_PASSWORD' => 'a-password-of-its-own']));
        $auth->bootstrapDefaults();
        $t->assertSame(['admin'], $auth->authenticate('admin@example.com', 'a-password-of-its-own')['roles'] ?? null);
    });

    $t->test('an existing installation starts without the setting, but the example password no longer works', static function () use ($t, $makeDb, $users): void {
        $db = $makeDb();
        $hasher = new PasswordHasher();
        $db->execute("INSERT INTO users(email, password_hash, display_name, created_at, updated_at) VALUES ('old@example.com', ?, 'Old', '2026-01-01', '2026-01-01')", [$hasher->hash('ChangeThisNow!')]);
        $auth = new AuthService($db, $hasher, new Config([]));
        $auth->bootstrapDefaults();
        $t->assertSame(1, $users($db));
        $t->assertSame(null, $auth->authenticate('old@example.com', 'ChangeThisNow!'));
    });

    $t->test('no example secret is built into the configuration', static function () use ($t, $root): void {
        // The shell can define these too, and Config reads all three places.
        $keys = ['BOOTSTRAP_ADMIN_EMAIL', 'BOOTSTRAP_ADMIN_PASSWORD', 'WEBHOOK_SIGNING_SECRET'];
        $env = $_ENV;
        $server = $_SERVER;
        $process = array_map(static fn (string $key): string|false => getenv($key), array_combine($keys, $keys));
        try {
            foreach ($keys as $key) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            }
            $config = Config::build('/tmp');
            $t->assertSame(['', ''], [$config->string('BOOTSTRAP_ADMIN_PASSWORD'), $config->string('WEBHOOK_SIGNING_SECRET')]);
        } finally {
            $_ENV = $env;
            $_SERVER = $server;
            foreach ($process as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
        $example = (string) file_get_contents($root . '/.env.example');
        $t->assertTrue(preg_match('/^(BOOTSTRAP_ADMIN_PASSWORD|WEBHOOK_SIGNING_SECRET)=.+$/m', $example) === 0, '.env.example has no usable secret');
    });

    $t->test('web and command line say that the setup is not complete', static function () use ($t, $root): void {
        $env = ['BOOTSTRAP_ADMIN_PASSWORD' => 'ChangeThisNow!'];
        $server = new TestServer($env);
        $response = $server->request('/login');
        $t->assertSame(503, $response['status']);
        $t->assertTrue(str_contains($response['body'], 'Setup is not complete') && !str_contains($response['body'], '.env'));
        $t->assertTrue(isset($response['headers']['content-security-policy']));
        $t->assertTrue(str_contains($server->log(), 'still has the example value'));

        $process = proc_open([PHP_BINARY, $root . '/bin/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['DB_PATH' => $server->dir . '/cli.sqlite'] + getenv());
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        $t->assertSame(1, proc_close($process));
        $t->assertTrue(!str_contains($output, 'up to date') && str_contains($error, 'BOOTSTRAP_ADMIN_PASSWORD still has the example value'), $error);
    });
};
