<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Controllers\ApiController;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Domain\Url\UrlNormalizer;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Security\PasswordHasher;
use BacklinkChecker\Security\TokenService;
use BacklinkChecker\Services\AuditService;
use BacklinkChecker\Services\AuthService;
use BacklinkChecker\Services\CurlTransport;
use BacklinkChecker\Services\HttpClient;
use BacklinkChecker\Services\ProjectService;
use BacklinkChecker\Services\TokenAuthService;
use BacklinkChecker\Services\WebhookService;
use BacklinkChecker\Tests\Support\FakeTransport;
use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/FakeTransport.php';
require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    /** A resolver that gives the next answer on every call, like a DNS server with a very short TTL. */
    $dns = static function (array ...$answers): Closure {
        return static function (string $host) use (&$answers): array {
            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        };
    };
    $router = dirname(__DIR__) . '/Support/target_router.php';
    $hits = static fn (TestServer $server): string => (string) @file_get_contents($server->dir . '/hits');

    $t->test('requests are pinned to the checked addresses', static function () use ($t, $dns): void {
        $transport = new FakeTransport([['body' => 'ok'], ['body' => 'ok'], ['body' => 'ok']]);
        $client = new HttpClient(new Config([]), $transport, $dns(['8.8.8.8', '2606:4700::1']));

        $client->getWithRedirects('https://a.example/x');
        $client->postJson('http://b.example/x', []);
        $client->getWithRedirects('https://' . FakeTransport::HOST . '/x');

        [$get, $post, $literal] = $transport->requests;
        $t->assertSame(['a.example:443:8.8.8.8,[2606:4700::1]', '*:443:8.8.8.8,[2606:4700::1]'], $get[CURLOPT_RESOLVE]);
        $t->assertSame(['b.example:80:8.8.8.8,[2606:4700::1]', '*:80:8.8.8.8,[2606:4700::1]'], $post[CURLOPT_RESOLVE]);
        $t->assertTrue(!isset($literal[CURLOPT_RESOLVE]), 'an address needs no lookup');
        foreach ($transport->requests as $options) {
            $t->assertSame(
                [false, '', CURLPROTO_HTTP | CURLPROTO_HTTPS, true, 2],
                [$options[CURLOPT_FOLLOWLOCATION], $options[CURLOPT_PROXY], $options[CURLOPT_PROTOCOLS], $options[CURLOPT_SSL_VERIFYPEER], $options[CURLOPT_SSL_VERIFYHOST]]
            );
        }
    });

    $t->test('a name that changes to an internal address is blocked on the next request', static function () use ($t, $dns): void {
        $redirect = ['status' => 302, 'headers' => ['Location: https://a.example/next']];
        $transport = new FakeTransport([$redirect]);
        $result = (new HttpClient(new Config([]), $transport, $dns(['8.8.8.8'], ['10.0.0.1'])))->getWithRedirects('https://a.example/');
        $t->assertSame(false, $result['ok']);
        $t->assertTrue(str_contains((string) $result['error'], 'internal networks'));
        $t->assertSame(1, count($transport->requests), 'the redirect is not followed');

        foreach (['https://a.example:6379/', 'http://[::1]/', 'file:///etc/passwd', 'gopher://a.example/'] as $location) {
            $transport = new FakeTransport([['status' => 302, 'headers' => ['Location: ' . $location]], ['body' => 'stays on the site']]);
            $result = (new HttpClient(new Config([]), $transport, $dns(['8.8.8.8'])))->getWithRedirects('https://a.example/');
            $t->assertTrue(!$result['ok'] || str_starts_with($result['final_url'], 'https://a.example/'), $location);
        }

        $transport = new FakeTransport([]);
        $result = (new HttpClient(new Config([]), $transport, $dns(['8.8.8.8', '::1'])))->postJson('https://a.example/', []);
        $t->assertSame([false, 0], [$result['ok'], count($transport->requests)], 'public A with a loopback AAAA');
    });

    $t->test('cURL connects to the pinned address and never to another one', static function () use ($t, $dns, $router, $hits): void {
        $server = new TestServer([], $router);
        $config = new Config(['OUTBOUND_ALLOWED_PORTS' => (string) $server->port]);
        // The guard sees a public address. $override then changes the options the way a rebinding or a parser difference would.
        $fetch = static function (callable $override) use ($config, $dns, $server): array {
            $transport = static fn (array $options, int $maxBytes): array => (new CurlTransport())($override($options) + $options, $maxBytes);

            return (new HttpClient($config, $transport, $dns(['8.8.8.8'])))->getWithRedirects('http://rebind.example:' . $server->port . '/secret');
        };
        $local = [CURLOPT_RESOLVE => ['rebind.example:' . $server->port . ':127.0.0.1']];

        $blocked = $fetch(static fn (array $options): array => $local);
        $t->assertSame([false, ''], [$blocked['ok'], $blocked['body']]);
        if (defined('CURLOPT_PREREQFUNCTION')) {
            $t->assertSame('', $hits($server), 'the request is not even sent');
        }

        // Without the check before the request (PHP 8.3 and older) the answer is still dropped.
        $dropped = $fetch(static fn (array $options): array => $local + (defined('CURLOPT_PREREQFUNCTION') ? [CURLOPT_PREREQFUNCTION => null] : []));
        $t->assertSame([false, '', 'SSRF: connected to an unchecked address'], [$dropped['ok'], $dropped['body'], $dropped['error']]);

        // The pin format that HttpClient writes is understood by cURL, for the host itself and for the "*" entry.
        foreach (['rebind.example', '*'] as $name) {
            $direct = (new CurlTransport())([
                CURLOPT_URL => 'http://rebind.example:' . $server->port . '/direct',
                CURLOPT_HEADER => true,
                CURLOPT_PROXY => '',
                CURLOPT_RESOLVE => [$name . ':' . $server->port . ':127.0.0.1,[::1]'],
            ], 10_000);
            $t->assertSame(200, $direct['status'], $name . ' ' . $direct['error']);
            $t->assertTrue(str_ends_with((string) $direct['raw'], 'internal page'), $name);
        }
    });

    $t->test('a response over the size limit is cut off', static function () use ($t, $router): void {
        $server = new TestServer([], $router);
        $client = static function (int $limit) use ($server): HttpClient {
            // Only this test may connect to the local server; the size limit is the real one.
            $transport = static fn (array $options, int $maxBytes): array => ['primary_ip' => ''] + (new CurlTransport())(
                [CURLOPT_URL => 'http://127.0.0.1:' . $server->port . '/large'] + (defined('CURLOPT_PREREQFUNCTION') ? [CURLOPT_PREREQFUNCTION => null] : []) + $options,
                $maxBytes
            );

            return new HttpClient(new Config(['SCAN_MAX_RESPONSE_BYTES' => $limit]), $transport);
        };

        $large = $client(65_536)->getWithRedirects('https://' . FakeTransport::HOST . '/');
        $t->assertSame([false, 200, '', 'Response is larger than 65536 bytes'], [$large['ok'], $large['status'], $large['body'], $large['error']]);

        $fits = $client(2_000_000)->getWithRedirects('https://' . FakeTransport::HOST . '/');
        $t->assertSame([true, 64 * 16_384], [$fits['ok'], strlen($fits['body'])]);

        $raw = (new CurlTransport())([CURLOPT_URL => 'http://127.0.0.1:' . $server->port . '/large', CURLOPT_HEADER => true, CURLOPT_PROXY => ''], 65_536);
        $t->assertTrue($raw['too_large'] && strlen($raw['raw']) <= 65_536, 'no more than the limit is kept');
    });

    $t->test('webhook test does not return the answer of the target', static function () use ($t): void {
        $dir = sys_get_temp_dir() . '/backlink_checker_webhook_' . uniqid('', true);
        $config = new Config(['WEBHOOK_SIGNING_SECRET' => 'global-secret', 'BOOTSTRAP_ADMIN_PASSWORD' => TestServer::PASSWORD]);
        $db = new Database($dir . '/app.sqlite');
        (new Migrator($db, dirname(__DIR__, 2) . '/migrations', new JsonLogger($dir . '/app.log')))->migrate();
        $auth = new AuthService($db, new PasswordHasher(), $config);
        $auth->bootstrapDefaults();
        $tokens = new TokenService($db);
        $plain = $tokens->createToken(1, 'T', ['webhooks:test'])['plain'];
        $transport = new FakeTransport([['body' => 'private answer'], ['status' => 404, 'body' => 'private answer'], ['error' => 'Connection refused by 10.0.0.1']]);
        $args = [];
        foreach ((new ReflectionMethod(ApiController::class, '__construct'))->getParameters() as $parameter) {
            $args[] = match ($type = $parameter->getType()->getName()) {
                TokenService::class => $tokens,
                AuditService::class => new AuditService($db),
                ProjectService::class => new ProjectService($db, new UrlNormalizer()),
                TokenAuthService::class => new TokenAuthService($tokens, $auth),
                WebhookService::class => new WebhookService(new HttpClient($config, $transport), $db, $config),
                Database::class => $db,
                default => (new ReflectionClass($type))->newInstanceWithoutConstructor(), // not used by this endpoint
            };
        }
        $api = new ApiController(...$args);
        foreach ([[200, '{"success":true,"status_code":200}'], [502, '{"success":false,"status_code":404}'], [502, '{"success":false,"status_code":0}']] as $expected) {
            $response = $api->testWebhook(new Request(['HTTP_AUTHORIZATION' => 'Bearer ' . $plain], [], ['url' => 'https://' . FakeTransport::HOST . '/hook'], [], ''));
            $t->assertSame($expected, [$response->status, $response->body]);
        }
        $api = $args = $auth = $tokens = $db = null;
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);

        $server = new TestServer();
        $json = ['Content-Type: application/json'];
        $token = json_decode($server->request('/api/v1/auth/login', (string) json_encode(['email' => TestServer::EMAIL, 'password' => TestServer::PASSWORD, 'scopes' => ['webhooks:test']]), $json)['body'], true)['token'];
        foreach (['http://127.0.0.1:' . $server->port . '/health', 'http://localhost/', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]/'] as $url) {
            $response = $server->request('/api/v1/webhooks/test', (string) json_encode(['url' => $url]), [...$json, 'Authorization: Bearer ' . $token]);
            $t->assertSame([502, '{"success":false,"status_code":0}'], [$response['status'], $response['body']], $url);
        }
    });
};
