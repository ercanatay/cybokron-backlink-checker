<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Domain\Enum\LinkType;
use BacklinkChecker\Domain\Url\LinkClassifier;
use BacklinkChecker\Domain\Url\UrlNormalizer;
use BacklinkChecker\Services\BacklinkAnalyzerService;
use BacklinkChecker\Services\HttpClient;
use BacklinkChecker\Tests\Support\FakeTransport;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/FakeTransport.php';

return static function (TestRunner $t): void {
    $base = 'https://' . FakeTransport::HOST;

    $analyze = static function (array $responses, ?FakeTransport &$transport = null, string $path = '/post') use ($base): array {
        $transport = new FakeTransport($responses);
        $analyzer = new BacklinkAnalyzerService(new HttpClient(new Config(['OUTBOUND_ALLOWED_PORTS' => '80,443,8443']), $transport), new UrlNormalizer(), new LinkClassifier());

        return $analyzer->analyze($base . $path, 'example.com');
    };

    $page = static fn(string $body, string $head = ''): array => ['body' => "<!doctype html><html><head>{$head}</head><body>{$body}</body></html>"];

    $t->test('analyzer classifies dofollow, nofollow, ugc and sponsored links', static function () use ($t, $analyze, $page): void {
        $result = $analyze([$page(
            '<a href="https://example.com/a">follow</a>'
            . '<a rel="NoFollow noopener" href="https://example.com/b">nofollow</a>'
            . '<a rel="ugc" href="https://www.example.com/c">ugc</a>'
            . '<a rel="sponsored nofollow" href="//blog.example.com/d">sponsored</a>'
            . '<a rel="noopener noreferrer" href="https://example.com/e">rel without directive</a>'
            . '<a href="https://other.test/">other</a><a href="/relative">relative</a>'
        )]);

        $t->assertSame(
            [LinkType::DOFOLLOW, LinkType::NOFOLLOW, LinkType::UGC, LinkType::SPONSORED, LinkType::DOFOLLOW],
            array_column($result['links'], 'link_type')
        );
        $t->assertTrue($result['backlink_found']);
        $t->assertSame(LinkType::DOFOLLOW, $result['best_link_type']);
        $t->assertSame('follow', $result['anchor_text']);
    });

    $t->test('analyzer picks the strongest link type', static function () use ($t, $analyze, $page): void {
        $nofollow = '<a rel="nofollow" href="https://example.com/">n</a>';
        $ugc = '<a rel="ugc" href="https://example.com/">u</a>';
        $sponsored = '<a rel="sponsored" href="https://example.com/">s</a>';

        $t->assertSame(LinkType::NOFOLLOW, $analyze([$page($nofollow)])['best_link_type']);
        $t->assertSame(LinkType::UGC, $analyze([$page($nofollow . $ugc)])['best_link_type']);
        $t->assertSame(LinkType::SPONSORED, $analyze([$page($nofollow . $ugc . $sponsored)])['best_link_type']);
        $t->assertSame(LinkType::NONE, $analyze([$page('<a href="https://other.test/">x</a>')])['best_link_type']);
    });

    $t->test('comma separated rel values are classified', static function () use ($t): void {
        $classifier = new LinkClassifier();
        $t->assertSame(LinkType::NOFOLLOW, $classifier->classify('nofollow,noopener'));
        $t->assertSame(LinkType::SPONSORED, $classifier->classify('ugc, sponsored'));
        $t->assertSame(LinkType::UGC, $classifier->classify('ugc'));
    });

    $t->test('meta robots noindex is detected', static function () use ($t, $analyze, $page): void {
        $cases = [
            '<meta name="robots" content="noindex, follow">' => true,
            '<META NAME="Robots" CONTENT="NOINDEX">' => true,
            '<meta name="googlebot" content="noindex">' => true,
            '<meta name="robots" content="none">' => true,
            '<meta name="robots" content="index, follow, max-image-preview:none">' => false,
            '<meta name="robots" content="index, max-image-preview: none">' => false,
            '<meta name="description" content="noindex">' => false,
            '' => false,
        ];
        foreach ($cases as $head => $expected) {
            $t->assertSame($expected, $analyze([$page('x', $head)])['robots_noindex'], (string) $head);
        }
    });

    $t->test('X-Robots-Tag noindex is detected', static function () use ($t, $analyze, $page): void {
        $cases = [
            [['X-Robots-Tag: noindex'], true],
            [['x-robots-tag: googlebot: NOINDEX, nofollow'], true],
            [['X-Robots-Tag: none'], true],
            [['X-Robots-Tag: noindex', 'X-Robots-Tag: noarchive'], true],
            [['X-Robots-Tag: max-image-preview:none'], false],
            [['X-Robots-Tag: nofollow'], false],
            [[], false],
        ];
        foreach ($cases as [$headers, $expected]) {
            $result = $analyze([$page('x') + ['headers' => $headers]]);
            $t->assertSame($expected, $result['x_robots_noindex'], implode(' | ', $headers));
            $t->assertSame(false, $result['robots_noindex']);
        }
    });

    $t->test('redirect locations are resolved and SSRF checked', static function () use ($t, $analyze, $page, $base): void {
        $cases = [
            ['/next', $base . ':8443/next'],
            ['//1.1.1.1/next', 'https://1.1.1.1/next'],
            ['http://1.1.1.1/next', 'http://1.1.1.1/next'],
        ];
        foreach ($cases as [$location, $expected]) {
            $result = $analyze([['status' => 301, 'headers' => ['Location: ' . $location]], $page('ok')], $transport, ':8443/post');
            $t->assertSame($expected, $result['final_url']);
            $t->assertSame($expected, $transport->requests[1][CURLOPT_URL]);
        }

        $blocked = $analyze([['status' => 302, 'headers' => ['Location: http://127.0.0.1/admin']]], $transport);
        $t->assertSame('fetch_error', $blocked['fetch_status']);
        $t->assertTrue(str_contains($blocked['error_message'], 'internal networks'), 'redirect to loopback must be blocked');
        $t->assertSame(1, count($transport->requests));
    });

    $t->test('files that are not pages are not parsed', static function () use ($t, $analyze, $page): void {
        $link = $page('<a href="https://example.com/">x</a>');
        foreach (['application/pdf', 'image/png; q=1', 'Application/Octet-Stream'] as $type) {
            $result = $analyze([$link + ['headers' => ['Content-Type: ' . $type]]]);
            $t->assertSame(['parse_error', false], [$result['fetch_status'], $result['backlink_found']], $type);
        }
        foreach (['text/html; charset=utf-8', 'application/xhtml+xml', 'text/plain', ''] as $type) {
            $result = $analyze([$link + ['headers' => ['Content-Type: ' . $type]]]);
            $t->assertSame(['ok', true], [$result['fetch_status'], $result['backlink_found']], $type);
        }
    });

    $t->test('one page cannot store an unlimited number of links or long anchors', static function () use ($t, $analyze, $page): void {
        $result = $analyze([$page(str_repeat('<a rel="nofollow" href="https://example.com/">n</a>', 1500) . '<a href="https://example.com/">' . str_repeat('ğ', 5000) . '</a>', '<meta charset="utf-8">')]);
        $t->assertSame(1000, count($result['links']));
        $t->assertSame(LinkType::DOFOLLOW, $result['best_link_type'], 'later links still count for the best type');
        $t->assertSame(str_repeat('ğ', 1000), $result['anchor_text']);
    });
};
