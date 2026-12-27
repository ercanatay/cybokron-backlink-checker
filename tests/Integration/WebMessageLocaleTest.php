<?php

declare(strict_types=1);

use BacklinkChecker\App;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Security\Csrf;
use BacklinkChecker\Security\TokenService;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    /**
     * Runs $scenario against an App with its own database, signed in as the bootstrap admin.
     *
     * @param callable(App, Closure, int, int):void $scenario
     */
    $withApp = static function (string $locale, callable $scenario): void {
        // Suppress "headers already sent" warnings, as in the other App-level tests.
        error_reporting(E_ALL & ~E_WARNING);

        $dir = sys_get_temp_dir() . '/backlink_checker_messages_' . uniqid('', true);
        $originalEnv = $_ENV;
        $_ENV['DB_PATH'] = $dir . '/app.sqlite';
        $_ENV['LOG_PATH'] = $dir . '/app.log';
        $_ENV['SECURITY_FORCE_HTTPS'] = 'false';

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION = [];

        try {
            $app = new App(dirname(__DIR__, 2));
            $userId = (int) $app->db()->fetchOne('SELECT id FROM users ORDER BY id LIMIT 1')['id'];
            $app->db()->execute('UPDATE users SET locale = ? WHERE id = ?', [$locale, $userId]);
            $_SESSION['user'] = ['id' => $userId, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => $locale, 'roles' => ['admin']];

            $post = static function (string $path, array $fields, array $server = []) use ($app): string {
                ob_start();
                $app->run(new Request(
                    $server + ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'],
                    [],
                    $fields + ['_csrf' => (new Csrf())->token()],
                    [],
                    ''
                ));

                return (string) ob_get_clean();
            };

            $post('/projects', ['name' => 'Acme', 'root_domain' => 'example.com']);
            $projectId = (int) $app->db()->fetchOne('SELECT id FROM projects')['id'];

            $scenario($app, $post, $projectId, $userId);
        } finally {
            $app = null;
            $_ENV = $originalEnv;
            $_SESSION = [];
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    };

    $tooManyUrls = implode("\n", array_map(static fn (int $i): string => 'https://example.org/' . $i, range(1, 501)));

    $t->test('web flash messages use the user locale', static function () use ($t, $withApp, $tooManyUrls): void {
        $withApp('tr-TR', static function (App $app, Closure $post, int $projectId) use ($t, $tooManyUrls): void {
            $t->assertSame(['type' => 'success', 'message' => 'Proje oluşturuldu'], $_SESSION['_flash'] ?? null);

            $base = '/projects/' . $projectId;
            $email = (string) $app->db()->fetchOne('SELECT email FROM users ORDER BY id LIMIT 1')['email'];
            $cases = [
                [$base . '/members', ['email' => $email, 'role' => 'admin'], 'success', 'Bu e-postaya sahip bir hesap varsa, artık projede bu role sahip.'],
                [$base . '/members', ['email' => 'nobody@example.com'], 'success', 'Bu e-postaya sahip bir hesap varsa, artık projede bu role sahip.'],
                [$base . '/members/remove', ['email' => 'nobody@example.com'], 'error', 'Bu e-posta adresine sahip bir kullanıcı bulunamadı'],
                [$base . '/notifications', ['channel' => 'email', 'destination' => 'a@example.com'], 'success', 'Bildirim eklendi'],
                [$base . '/notifications', ['channel' => 'sms', 'destination' => '1'], 'error', 'Geçersiz bildirim kanalı'],
                [$base . '/scans', ['urls' => 'https://example.org/a'], 'success', 'Tarama kuyruğa alındı'],
                [$base . '/scans', ['urls' => ''], 'error', 'En az bir geçerli URL gereklidir'],
                [$base . '/scans', ['urls' => $tooManyUrls], 'error', 'Tarama başına en fazla 500 URL'],
                [$base . '/scans', ['urls' => 'https://example.org/a', 'root_domain' => ''], 'error', 'Geçersiz kök alan adı'],
                [$base . '/saved-views', ['name' => 'V'], 'success', 'Kayıtlı görünüm eklendi'],
                [$base . '/schedules', ['name' => 'S', 'targets' => 'https://example.org/a'], 'success', 'Zamanlama oluşturuldu'],
                [$base . '/schedules', ['name' => 'S', 'rrule' => 'FREQ=DAILY'], 'error', 'Desteklenmeyen RRULE. Saatlik veya haftalık kural biçimini kullanın'],
            ];

            foreach ($cases as [$path, $fields, $type, $message]) {
                unset($_SESSION['_flash']);
                $post($path, $fields);
                $t->assertSame(['type' => $type, 'message' => $message], $_SESSION['_flash'] ?? null, $path);
            }
        });
    });

    $t->test('project form errors use the user locale', static function () use ($t, $withApp): void {
        $withApp('tr-TR', static function (App $app, Closure $post) use ($t): void {
            $t->assertTrue(str_contains($post('/projects', ['name' => '', 'root_domain' => 'example.com']), 'Proje adı gereklidir'), 'missing name');
            $t->assertTrue(str_contains($post('/projects', ['name' => 'B', 'root_domain' => '']), 'Geçersiz kök alan adı'), 'missing root domain');
        });
    });

    $t->test('API validation messages stay in English', static function () use ($t, $withApp, $tooManyUrls): void {
        $withApp('tr-TR', static function (App $app, Closure $post, int $projectId, int $userId) use ($t, $tooManyUrls): void {
            $token = (new TokenService($app->db()))->createToken($userId, 'T', ['projects:write', 'scans:write', 'schedules:write']);
            $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token['plain']];
            $cases = [
                ['/api/v1/projects', ['name' => ''], 'Project name is required'],
                ['/api/v1/projects', ['name' => 'B'], 'Valid root domain is required'],
                ['/api/v1/scans', ['project_id' => $projectId, 'root_domain' => ''], 'Invalid root domain'],
                ['/api/v1/scans', ['project_id' => $projectId], 'At least one valid URL is required'],
                ['/api/v1/scans', ['project_id' => $projectId, 'urls' => $tooManyUrls], 'Maximum 500 URLs per scan'],
                ['/api/v1/schedules', ['project_id' => $projectId, 'rrule' => 'FREQ=DAILY'], 'Unsupported RRULE. Use hourly or weekly rule format'],
            ];

            foreach ($cases as [$path, $fields, $message]) {
                $t->assertSame(
                    ['error' => ['code' => 'validation_error', 'message' => $message]],
                    json_decode($post($path, $fields, $server), true),
                    $path
                );
            }
        });
    });
};
