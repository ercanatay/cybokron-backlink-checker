<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

// Reads the files only; nothing is built.
return static function (TestRunner $t): void {
    $read = static fn (string $file): string => (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

    $t->test('images contain no secrets and do not run as root', static function () use ($t, $read): void {
        $ignored = preg_split('/\R/', trim($read('.dockerignore'))) ?: [];
        foreach (['**/.env', '**/.env.*', 'data', 'storage', '.git', '**/*.sqlite*'] as $entry) {
            $t->assertTrue(in_array($entry, $ignored, true), $entry);
        }

        preg_match_all('/^USER (.+)$/m', $read('Dockerfile'), $users);
        $t->assertSame('www-data', end($users[1]));
        $t->assertTrue(str_contains($read('Dockerfile'), 'php.ini-production'));
    });

    $t->test('containers get neither the source folder nor a public port', static function () use ($t, $read): void {
        $compose = $read('docker-compose.yml');
        $t->assertTrue(!preg_match('~^\s*- \./?:~m', $compose), 'the project folder with .env is not mounted');
        preg_match_all('/^\s*- "([^"]*):80"$/m', $compose, $ports);
        $t->assertSame(['127.0.0.1:8080'], $ports[1]);
        $t->assertSame(substr_count($compose, 'container_name:'), substr_count($compose, 'no-new-privileges:true'));

        $web = substr($compose, (int) strpos($compose, "\n  web:"), (int) strpos($compose, "\n  worker:") - (int) strpos($compose, "\n  web:"));
        $t->assertTrue(!str_contains($web, 'app_data') && !str_contains($web, 'app_storage') && !str_contains($web, 'env_file'), 'the web server needs no data');
        $t->assertTrue(str_contains($read('docs/nginx/default.conf'), 'server_tokens off;'));
    });
};
