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

    $t->test('public/ contains nothing but the entry point and assets', static function () use ($t, $root): void {
        $t->assertSame(['.htaccess', 'assets', 'index.php'], array_values(array_diff(scandir($root . '/public') ?: [], ['.', '..', '.DS_Store'])));
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public/assets', FilesystemIterator::SKIP_DOTS)) as $file) {
            $t->assertTrue(in_array($file->getExtension(), ['css', 'js', 'woff2', 'txt', 'DS_Store'], true), $file->getFilename());
        }
    });
};
