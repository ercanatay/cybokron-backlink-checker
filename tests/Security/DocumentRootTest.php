<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);

    $t->test('Apache serves only public/, even with the project folder as document root', static function () use ($t, $root): void {
        preg_match_all('~^<IfModule (!?)mod_rewrite\.c>\R(.*?)^</IfModule>~ms', (string) file_get_contents($root . '/.htaccess'), $blocks);
        $t->assertSame(['', '!'], $blocks[1]);
        $t->assertSame(['RewriteEngine On', 'RewriteRule ^(.*)$ public/$1 [L]'], array_map('trim', explode("\n", trim($blocks[2][0]))), 'no conditions: existing files are no exception');
        $t->assertSame('Require all denied', trim($blocks[2][1]));

        // Its own rewrite rules replace those of the folder above. It must not open what the folder above closes.
        $public = (string) file_get_contents($root . '/public/.htaccess');
        $t->assertTrue(str_contains($public, 'RewriteEngine On') && !str_contains($public, 'Require'));
    });

    $t->test('the Nginx examples serve public/ without hidden files', static function () use ($t, $root): void {
        foreach (['default.conf' => 1, 'https.conf' => 3] as $file => $servers) {
            $config = (string) preg_replace('/^\s*#.*\R/m', '', (string) file_get_contents($root . '/docs/nginx/' . $file));
            $t->assertSame($servers, preg_match_all('/^server \{\R(.*?)^\}/ms', $config, $blocks), $file);
            $t->assertSame($servers, substr_count($config, 'server_tokens off;'), $file);

            // The block that serves the application.
            $server = end($blocks[1]);
            $t->assertSame(1, preg_match_all('~^  root (.+);$~m', $server, $roots), $file . ' root');
            $t->assertSame('public', basename($roots[1][0]), $file);
            preg_match_all('/^  location (.+?) \{\R(.*?)^  \}/ms', $server, $locations);
            $locations = array_combine($locations[1], $locations[2]);

            // Nginx takes the first expression that matches, so hidden files come first.
            $t->assertSame(['~ /\.(?!well-known/)', '/', '~ \.php$', '~* \.(css|js|png|jpg|jpeg|gif|svg|ico|woff2)$'], array_keys($locations), $file);
            $t->assertSame('return 404;', trim($locations['~ /\.(?!well-known/)']), $file);
            foreach (['/.htaccess' => 1, '/.env' => 1, '/assets/.git/config' => 1, '/.well-known/acme-challenge/x' => 0, '/assets/bc.css' => 0] as $path => $isHidden) {
                $t->assertSame($isHidden, preg_match('~/\.(?!well-known/)~', $path), $path);
            }
            $t->assertTrue(str_contains($locations['/'], 'try_files $uri /index.php?$query_string;'), $file);
            $t->assertSame(1, preg_match('~SCRIPT_FILENAME \S+/index\.php;~', $locations['~ \.php$']), $file . ' runs only the entry point');
            $t->assertTrue(!str_contains($locations['~ \.php$'], 'add_header'), $file . ': the application sends its headers itself');
            foreach (['/', '~* \.(css|js|png|jpg|jpeg|gif|svg|ico|woff2)$'] as $files) {
                $t->assertTrue(str_contains($locations[$files], 'add_header X-Content-Type-Options "nosniff" always;'), $file . ' ' . $files);
            }
        }

        $t->assertTrue(!str_contains((string) preg_replace('/^\s*#.*\R/m', '', (string) file_get_contents($root . '/docs/nginx/https.conf')), 'TLSv1.1'));
    });

    $t->test('public/ contains nothing but the entry point and assets', static function () use ($t, $root): void {
        $t->assertSame(['.htaccess', 'assets', 'index.php'], array_values(array_diff(scandir($root . '/public') ?: [], ['.', '..', '.DS_Store'])));
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public/assets', FilesystemIterator::SKIP_DOTS)) as $file) {
            $t->assertTrue(in_array($file->getExtension(), ['css', 'js', 'woff2', 'txt', 'DS_Store'], true), $file->getFilename());
        }
    });
};
