<?php

declare(strict_types=1);

use BacklinkChecker\App;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Security\Csrf;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $session
     */
    $render = static function (?string $acceptLanguage, string $path = '/login', array $post = [], array $session = [], string $default = 'tr-TR'): string {
        // Suppress "headers already sent" warnings, as in the other App-level tests.
        error_reporting(E_ALL & ~E_WARNING);

        $dir = sys_get_temp_dir() . '/backlink_checker_locale_' . uniqid('', true);
        $originalEnv = $_ENV;
        $_ENV['DB_PATH'] = $dir . '/app.sqlite';
        $_ENV['LOG_PATH'] = $dir . '/app.log';
        $_ENV['APP_DEFAULT_LOCALE'] = $default;
        $_ENV['SECURITY_FORCE_HTTPS'] = 'false';
        unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
        if ($acceptLanguage !== null) {
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $acceptLanguage;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION = $session;

        try {
            $app = new App(dirname(__DIR__, 2));
            if (isset($session['user'])) {
                $app->db()->execute('UPDATE users SET locale = ? WHERE id = ?', [$session['user']['locale'], $session['user']['id']]);
            }
            if ($post !== []) {
                $post['_csrf'] = (new Csrf())->token();
            }
            ob_start();
            $app->run(new Request(
                ['REQUEST_METHOD' => $post === [] ? 'GET' : 'POST', 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'],
                [],
                $post,
                [],
                ''
            ));

            return (string) ob_get_clean();
        } finally {
            $app = null;
            $_ENV = $originalEnv;
            $_SESSION = [];
            unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    };

    $t->test('login page follows Accept-Language', static function () use ($t, $render): void {
        $tr = $render('tr-TR,tr;q=0.9,en;q=0.8', default: 'en-US');
        $t->assertTrue(str_contains($tr, '<html lang="tr-TR" dir="ltr">'), 'Turkish lang attribute');
        $t->assertTrue(str_contains($tr, 'Çalışma alanına giriş yap'), 'Turkish title');

        $en = $render('en-US,en;q=0.9');
        $t->assertTrue(str_contains($en, '<html lang="en-US" dir="ltr">'), 'English lang attribute');

        $ar = $render('ar');
        $t->assertTrue(str_contains($ar, '<html lang="ar-SA" dir="rtl">'), 'Arabic is rendered RTL');
    });

    $t->test('login page falls back to APP_DEFAULT_LOCALE', static function () use ($t, $render): void {
        $t->assertTrue(str_contains($render(null), '<html lang="tr-TR"'), 'without Accept-Language');
        $t->assertTrue(str_contains($render('ja-JP,ja;q=0.9'), '<html lang="tr-TR"'), 'with an unsupported language');
    });

    $t->test('guest error messages use the detected locale', static function () use ($t, $render): void {
        $html = $render('tr-TR', post: ['email' => 'nobody@example.com', 'password' => 'wrong']);
        $t->assertTrue(str_contains($html, 'E-posta veya şifre hatalı.'));
    });

    $t->test('signed-in user locale wins over Accept-Language', static function () use ($t, $render): void {
        $user = ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'de-DE', 'roles' => ['admin']];
        $html = $render('tr-TR', '/dashboard', session: ['user' => $user, 'guest_locale' => 'tr-TR']);
        $t->assertTrue(str_contains($html, '<html lang="de-DE"'));
    });
};
