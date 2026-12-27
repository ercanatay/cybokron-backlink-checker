<?php

declare(strict_types=1);

use BacklinkChecker\Security\SsrfGuard;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $t->test('SSRF guard blocks localhost', static function () use ($t): void {
        $threw = false;
        try {
            SsrfGuard::assertExternalUrl('http://127.0.0.1/admin');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $t->assertTrue($threw, 'Should block 127.0.0.1');
    });

    $t->test('SSRF guard blocks private 10.x range', static function () use ($t): void {
        $threw = false;
        try {
            SsrfGuard::assertExternalUrl('http://10.0.0.1/internal');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $t->assertTrue($threw, 'Should block 10.0.0.1');
    });

    $t->test('SSRF guard blocks cloud metadata endpoint', static function () use ($t): void {
        $threw = false;
        try {
            SsrfGuard::assertExternalUrl('http://169.254.169.254/latest/meta-data/');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $t->assertTrue($threw, 'Should block 169.254.169.254');
    });

    $t->test('SSRF guard blocks private 192.168.x range', static function () use ($t): void {
        $threw = false;
        try {
            SsrfGuard::assertExternalUrl('http://192.168.1.1/');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $t->assertTrue($threw, 'Should block 192.168.1.1');
    });

    $t->test('SSRF guard blocks non-HTTP schemes', static function () use ($t): void {
        $threw = false;
        try {
            SsrfGuard::assertExternalUrl('file:///etc/passwd');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $t->assertTrue($threw, 'Should block file:// scheme');
    });

    $t->test('SSRF guard blocks invalid URLs', static function () use ($t): void {
        $threw = false;
        try {
            SsrfGuard::assertExternalUrl('not-a-url');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $t->assertTrue($threw, 'Should block invalid URLs');
    });

    $t->test('SSRF guard allows public IPs', static function () use ($t): void {
        // Use an IP directly to avoid DNS dependency in CI/sandboxed environments
        $threw = false;
        try {
            SsrfGuard::assertExternalUrl('https://93.184.216.34/webhook');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $t->assertTrue(!$threw, 'Should allow public IP addresses');
    });

    $blocks = static function (string $url, ?callable $resolver = null, array $ports = SsrfGuard::DEFAULT_PORTS): bool {
        try {
            SsrfGuard::resolve($url, $resolver, $ports);
            return false;
        } catch (\InvalidArgumentException) {
            return true;
        }
    };

    $t->test('SSRF guard blocks every special-purpose range', static function () use ($t, $blocks): void {
        $blocked = [
            '0.0.0.0', '10.255.255.255', '100.64.0.1', '100.100.100.200', '100.127.255.255', '127.1.2.3', '168.63.129.16', '169.254.169.254',
            '172.16.0.1', '172.31.255.255', '192.0.0.192', '192.0.2.1', '192.88.99.1', '192.168.0.1', '198.18.0.1', '198.19.255.255', '198.51.100.7',
            '203.0.113.7', '224.0.0.1', '239.255.255.250', '240.0.0.1', '255.255.255.255',
            '[::]', '[::1]', '[::ffff:127.0.0.1]', '[::ffff:8.8.8.8]', '[::127.0.0.1]', '[64:ff9b::7f00:1]', '[64:ff9b:1::1]', '[100::1]', '[2001::1]',
            '[2001:db8::1]', '[2002:7f00:1::1]', '[3fff::1]', '[5f00::1]', '[fc00::1]', '[fd00:ec2::254]', '[fe80::1]', '[fec0::1]', '[ff02::1]',
        ];
        foreach ($blocked as $host) {
            $t->assertTrue($blocks('http://' . $host . '/'), $host . ' as an address');
            $t->assertTrue($blocks('http://name.example/', static fn (): array => [trim($host, '[]')]), $host . ' behind a name');
        }
        foreach (['8.8.8.8', '100.63.255.255', '100.128.0.1', '172.15.0.1', '172.32.0.1', '198.17.0.1', '223.255.255.255', '[2606:4700:4700::1111]', '[2a00:1450:4001::1]'] as $host) {
            $t->assertTrue(!$blocks('https://' . $host . '/'), $host . ' is public');
        }
    });

    $t->test('SSRF guard blocks other spellings of an address', static function () use ($t, $blocks): void {
        $public = static fn (): array => ['8.8.8.8'];
        foreach (['2130706433', '0x7f000001', '0x7f.0.0.1', '0177.0.0.1', '127.1', '127.0.0.1.', '1.2.3.4.5', "a\nb", 'a b', 'ex%61mple.com', '[::1%25lo0]'] as $host) {
            $t->assertTrue($blocks('http://' . $host . '/', $public), $host);
        }
        $t->assertTrue($blocks('http://example.com\\@127.0.0.1/', $public));
        $t->assertTrue($blocks('http://example.com@127.0.0.1/', $public));
        $t->assertTrue(!$blocks('http://user:pass@my_host.example.com./', $public));
    });

    $t->test('SSRF guard checks every resolved address and returns them', static function () use ($t, $blocks): void {
        $t->assertTrue($blocks('https://a.example/', static fn (): array => ['8.8.8.8', '::1']), 'public A with a loopback AAAA');
        $t->assertTrue($blocks('https://a.example/', static fn (): array => ['8.8.8.8', '10.0.0.1']), 'one private A');
        $t->assertTrue($blocks('https://a.example/', static fn (): array => []), 'no address');
        $t->assertSame(
            ['host' => 'a.example', 'port' => 443, 'ips' => ['8.8.8.8', '2606:4700::1']],
            SsrfGuard::resolve('https://A.example/x', static fn (): array => ['8.8.8.8', '2606:4700::1', '8.8.8.8'])
        );
    });

    $t->test('SSRF guard limits the ports', static function () use ($t, $blocks): void {
        foreach ([22, 25, 6379, 8080] as $port) {
            $t->assertTrue($blocks('http://8.8.8.8:' . $port . '/'), (string) $port);
        }
        $t->assertTrue(!$blocks('https://8.8.8.8:80/') && !$blocks('http://8.8.8.8:443/'));
        $t->assertTrue(!$blocks('http://8.8.8.8:8443/', null, [8443]) && $blocks('http://8.8.8.8/', null, [8443]), 'configured ports');
    });
};
