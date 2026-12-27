<?php

declare(strict_types=1);

use BacklinkChecker\Http\SecurityHeaders;
use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);

    $t->test('the policy allows no inline code', static function () use ($t): void {
        $policy = [];
        foreach (array_filter(array_map('trim', explode(';', SecurityHeaders::ALL['Content-Security-Policy']))) as $directive) {
            [$name, $sources] = explode(' ', $directive, 2);
            $policy[$name] = $sources;
        }
        $t->assertSame(["'self'", "'self'", "'self'"], [$policy['default-src'], $policy['script-src'], $policy['style-src']]);
        $t->assertSame(["'none'", "'none'", "'none'", "'self'"], [$policy['object-src'], $policy['base-uri'], $policy['frame-ancestors'], $policy['form-action']]);
        $t->assertTrue(!str_contains(SecurityHeaders::ALL['Content-Security-Policy'], 'unsafe'));
    });

    $t->test('templates have no style attributes, event attributes or scripts of their own', static function () use ($t, $root): void {
        $files = [...glob($root . '/templates/*.php') ?: [], ...glob($root . '/templates/partials/*.php') ?: []];
        $t->assertTrue(count($files) > 15);
        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            $t->assertSame(0, preg_match('/\sstyle\s*=\s*["\']|<style|\son[a-z]+\s*=\s*["\']|javascript:/i', $code, $match), basename($file) . ' ' . ($match[0] ?? ''));
            $t->assertSame(0, preg_match('/<script(?![^>]*\ssrc=")/i', $code), basename($file) . ' has an inline script');
        }
    });

    $t->test('every class for a column width exists', static function () use ($t, $root): void {
        $css = (string) file_get_contents($root . '/public/assets/bc.css');
        preg_match_all('/\bw-(?:\d+|<\?= [^>]*\? (\d+) : (\d+) \?>)/', implode('', array_map(file_get_contents(...), glob($root . '/templates/*.php') ?: [])), $matches);
        $widths = array_unique(array_merge(array_map(static fn (string $class): string => substr($class, 2), array_filter($matches[0], static fn (string $class): bool => ctype_digit(substr($class, 2)))), array_filter($matches[1]), array_filter($matches[2])));
        $t->assertTrue(count($widths) >= 14);
        foreach ($widths as $width) {
            $t->assertTrue(str_contains($css, '.w-' . $width . '{width:' . $width . '%}'), $width);
        }
    });

    $t->test('pages load only files that exist and are served', static function () use ($t): void {
        $server = new TestServer();
        $pages = [$server->request('/login'), $server->request('/nope')];
        $server->login();
        $token = $server->csrf('/dashboard');
        $server->request('/projects', "_csrf={$token}&name=P&root_domain=example.com");
        $server->request('/projects/1/scans', "_csrf={$token}&urls=https://example.org/a");
        array_push($pages, $server->request('/dashboard'), $server->request('/projects/1'), $server->request('/scans/1'));

        $files = [];
        foreach ($pages as $page) {
            $t->assertSame(SecurityHeaders::ALL['Content-Security-Policy'], $page['headers']['content-security-policy'] ?? null);
            preg_match_all('/<script[^>]*>(.*?)<\/script>/s', $page['body'], $scripts);
            $t->assertSame([], array_filter($scripts[1]), 'inline script');
            $t->assertTrue(preg_match('/\sstyle="/', $page['body']) === 0, 'style attribute');
            preg_match_all('/(?:src|href)="(\/assets\/[^"]+)"/', $page['body'], $urls);
            $files = [...$files, ...$urls[1]];
        }
        $files = array_values(array_unique($files));
        $t->assertSame(4, count($files), implode(', ', $files));
        foreach ($files as $file) {
            $response = $server->request($file);
            $t->assertSame(200, $response['status'], $file);
            $t->assertTrue(preg_match('/\?v=[1-9]\d+$/', $file) === 1, $file);
            $t->assertTrue(str_contains($response['headers']['content-type'], str_contains($file, '.js') ? 'javascript' : 'css'), $file);
        }
    });
};
