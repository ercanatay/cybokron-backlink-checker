<?php

declare(strict_types=1);

use BacklinkChecker\Tests\Support\TestServer;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/TestServer.php';

return static function (TestRunner $t): void {
    $check = static function (array $response, int $status, string $case) use ($t): void {
        $t->assertSame($status, $response['status'], $case);
        foreach (['Warning', 'Array to string', 'Stack trace', '.php'] as $leak) {
            $t->assertTrue(!str_contains($response['body'], $leak), $case . ' leaks ' . $leak);
        }
        $t->assertTrue(str_contains($response['headers']['content-security-policy'] ?? '', "default-src 'self'"), $case . ' has a CSP');
        $t->assertSame('DENY', $response['headers']['x-frame-options'] ?? null, $case);
        $t->assertSame('nosniff', $response['headers']['x-content-type-options'] ?? null, $case);
        $t->assertSame(null, $response['headers']['x-powered-by'] ?? null, $case);
    };

    $t->test('list values in form fields get a controlled answer with every security header', static function () use ($t, $check): void {
        $server = new TestServer();
        foreach (['/logout', '/login', '/projects', '/login/'] as $path) {
            $check($server->request($path, '_csrf[]=a'), $path === '/projects' ? 302 : 400, $path . ' token');
        }
        $token = $server->csrf('/login');
        foreach (['email', 'password'] as $field) {
            $check($server->request('/login', "_csrf={$token}&{$field}[]=a"), 400, 'login ' . $field);
        }

        $server->login();
        $token = $server->csrf('/dashboard');
        $t->assertSame(302, $server->request('/projects', "_csrf={$token}&name=P&root_domain=example.com")['status']);
        $forms = [
            '/projects' => ['name', 'root_domain', 'description'],
            '/projects/1/members' => ['email', 'role'],
            '/projects/1/notifications' => ['channel', 'destination', 'secret'],
            '/projects/1/scans' => ['root_domain', 'provider', 'urls[0]'],
            '/projects/1/saved-views' => ['name', 'status', 'link_type', 'search', 'sort'],
            '/projects/1/schedules' => ['name', 'root_domain', 'rrule', 'timezone', 'targets[0]'],
            '/settings' => ['locale', 'retention_days'],
            '/api-tokens' => ['name', 'scopes'],
        ];
        foreach ($forms as $path => $fields) {
            foreach ($fields as $field) {
                $response = $server->request($path, "_csrf={$token}&{$field}[]=a");
                $check($response, 400, $path . ' ' . $field);
                $t->assertTrue(str_contains($response['body'], 'The request contains a value in the wrong format.'), $path . ' ' . $field);
            }
        }
        $t->assertSame(302, $server->request('/projects/1/scans', "_csrf={$token}&urls=https://example.org/a")['status']);
        $check($server->request('/scans/1/export?format[]=csv'), 400, 'export list');
        $check($server->request('/scans/1/export?format=exe'), 422, 'export format');
        $check($server->request('/scans/1?status[]=ok&search[a]=b'), 200, 'filters');
    });

    $t->test('list values in API fields get a validation error', static function () use ($t, $check): void {
        $server = new TestServer();
        $json = ['Content-Type: application/json'];
        $check($server->request('/api/v1/auth/login', '{"email":["a"],"password":"b"}', $json), 422, 'login');
        $check($server->request('/api/v1/auth/login', 'email[]=a'), 422, 'login form');

        $token = json_decode($server->request('/api/v1/auth/login', (string) json_encode(['email' => TestServer::EMAIL, 'password' => TestServer::PASSWORD, 'scopes' => ['*']]), $json)['body'], true)['token'];
        $auth = [...$json, 'Authorization: Bearer ' . $token];
        $t->assertSame(201, $server->request('/api/v1/projects', '{"name":"P","root_domain":"example.com"}', $auth)['status']);
        $cases = [
            ['/api/v1/projects', '{"name":["P"]}', 'name'],
            ['/api/v1/scans', '{"project_id":[1],"urls":["https://example.org/"]}', 'project_id'],
            ['/api/v1/scans', '{"project_id":1,"urls":[["https://example.org/"]]}', 'urls'],
            ['/api/v1/schedules', '{"project_id":1,"targets":[{"a":1}]}', 'targets'],
            ['/api/v1/schedules', '{"project_id":1,"timezone":{}}', 'timezone'],
            ['/api/v1/webhooks/test', '{"url":["https://example.org/"]}', 'url'],
        ];
        foreach ($cases as [$path, $body, $field]) {
            $response = $server->request($path, $body, $auth);
            $check($response, 422, $path . ' ' . $field);
            $error = json_decode($response['body'], true)['error'];
            $t->assertSame(['validation_error', 'Invalid value for "' . $field . '"'], [$error['code'], $error['message']]);
        }
    });

    $t->test('an application that cannot start answers without details', static function () use ($t, $check): void {
        $server = new TestServer(['DB_PATH' => '/dev/null/app.sqlite']);
        $check($server->request('/login'), 500, 'start');
        $t->assertTrue(str_contains($server->log(), 'could not start'), 'the log has the reason');
    });
};
