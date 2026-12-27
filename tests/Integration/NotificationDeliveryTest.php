<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Services\HttpClient;
use BacklinkChecker\Services\NotificationService;
use BacklinkChecker\Services\QueueService;
use BacklinkChecker\Services\WebhookService;
use BacklinkChecker\Tests\Support\FakeTransport;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/FakeTransport.php';

return static function (TestRunner $t): void {
    $hook = 'https://' . FakeTransport::HOST . '/hook';

    /**
     * @param array<int, array<string, mixed>> $responses
     */
    $setup = static function (string $channel, string $destination, array $responses = [], ?string $secret = null, string $globalSecret = 'global-secret'): object {
        $db = new Database(sys_get_temp_dir() . '/backlink_checker_notify_' . uniqid('', true) . '.sqlite');
        (new Migrator($db, dirname(__DIR__, 2) . '/migrations', new JsonLogger(sys_get_temp_dir() . '/backlink_checker_test.log')))->migrate();
        $now = gmdate('c');
        $db->execute('INSERT INTO users(email, password_hash, display_name, locale, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', ['a@example.com', 'x', 'A', 'en-US', $now, $now]);
        $db->execute('INSERT INTO projects(name, description, root_domain, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', ['P', '', 'example.com', 1, $now, $now]);
        $db->execute('INSERT INTO scans(project_id, requested_by, status, provider, root_domain, total_targets, processed_targets, correlation_id, created_at, updated_at) VALUES (1, 1, ?, ?, ?, 3, 3, ?, ?, ?)', ['completed', 'moz', 'example.com', 'c', $now, $now]);
        $db->execute(
            'INSERT INTO notifications(project_id, channel, event_type, destination, secret, is_active, created_by, created_at, updated_at) VALUES (1, ?, ?, ?, ?, 1, 1, ?, ?)',
            [$channel, 'scan.completed', $destination, $secret, $now, $now]
        );

        $config = new Config([
            'QUEUE_MAX_ATTEMPTS' => 3,
            'WEBHOOK_SIGNING_SECRET' => $globalSecret,
            'SLACK_WEBHOOK_URL' => 'https://' . FakeTransport::HOST . '/global-slack',
            'SMTP_FROM' => "sender@example.com\r\nBcc: evil@example.com",
        ]);
        $ctx = new stdClass();
        $ctx->db = $db;
        $ctx->mails = [];
        $ctx->transport = new FakeTransport($responses);
        $http = new HttpClient($config, $ctx->transport);
        $ctx->queue = new QueueService($db, $config);
        $ctx->webhooks = new WebhookService($http, $db, $config);
        $ctx->notify = static function () use ($db, $config, $http, $ctx): void {
            $service = new NotificationService($db, $config, $http, $ctx->queue, static function (string ...$mail) use ($ctx): bool {
                $ctx->mails[] = $mail;
                return true;
            });
            $service->notifyScanCompleted((array) $db->fetchOne('SELECT * FROM scans WHERE id = 1'));
        };

        return $ctx;
    };

    $t->test('email notification uses SMTP_FROM and strips header injection', static function () use ($t, $setup): void {
        $ctx = $setup('email', 'team@example.com');
        ($ctx->notify)();

        $t->assertSame(1, count($ctx->mails));
        [$to, $subject, $body, $headers] = $ctx->mails[0];
        $t->assertSame('team@example.com', $to);
        $t->assertTrue(str_contains($subject, '#1'));
        $t->assertTrue(str_contains($body, 'Processed: 3/3'));
        $t->assertSame('From: sender@example.comBcc: evil@example.com', $headers);

        $invalid = $setup('email', 'not-an-address');
        ($invalid->notify)();
        $t->assertSame([], $invalid->mails);
    });

    $t->test('slack notification posts text and falls back to the global webhook', static function () use ($t, $setup, $hook): void {
        $ctx = $setup('slack', $hook, [['status' => 200, 'body' => 'ok']]);
        ($ctx->notify)();
        $t->assertSame($hook, $ctx->transport->requests[0][CURLOPT_URL]);
        $t->assertSame('{"text":"Scan #1 completed (completed) - 3/3 targets"}', $ctx->transport->requests[0][CURLOPT_POSTFIELDS]);

        $global = $setup('slack', '', [['status' => 200]]);
        ($global->notify)();
        $t->assertTrue(str_ends_with($global->transport->requests[0][CURLOPT_URL], '/global-slack'));
    });

    $t->test('webhook is queued, signed and logged', static function () use ($t, $setup, $hook): void {
        foreach (['project-secret' => 'project-secret', '' => 'global-secret'] as $secret => $expectedSecret) {
            $ctx = $setup('webhook', $hook, [['status' => 204]], $secret);
            ($ctx->notify)();
            $t->assertSame([], $ctx->transport->requests, 'delivery must happen in the worker');

            $job = $ctx->queue->reserveNext();
            $t->assertSame('webhook.deliver', $job['type']);
            $result = $ctx->webhooks->deliverJob($job, json_decode($job['payload_json'], true));

            $t->assertTrue($result['success']);
            $body = $ctx->transport->requests[0][CURLOPT_POSTFIELDS];
            $t->assertSame(hash_hmac('sha256', $body, $expectedSecret), $ctx->transport->header(0, 'X-Backlink-Signature'));
            $t->assertSame('scan.completed', $ctx->transport->header(0, 'X-Backlink-Event'));
            $t->assertSame('1', $ctx->transport->header(0, 'X-Backlink-Attempt'));

            $row = $ctx->db->fetchOne('SELECT * FROM webhook_deliveries');
            $t->assertSame([204, 1, 1], [(int) $row['status_code'], (int) $row['success'], (int) $row['attempt']]);
        }
    });

    $t->test('webhook is not signed with an empty or published secret', static function () use ($t, $setup, $hook): void {
        foreach ([['', '', null], [null, 'change_webhook_secret', null], ['change_webhook_secret', 'global-secret', null], ['own', '', 'own']] as [$secret, $global, $expected]) {
            $ctx = $setup('webhook', $hook, [['status' => 204]], $secret, $global);
            ($ctx->notify)();
            $job = $ctx->queue->reserveNext();
            $t->assertTrue($ctx->webhooks->deliverJob($job, json_decode($job['payload_json'], true))['success']);
            $body = $ctx->transport->requests[0][CURLOPT_POSTFIELDS];
            $t->assertSame($expected === null ? null : hash_hmac('sha256', $body, $expected), $ctx->transport->header(0, 'X-Backlink-Signature'));
        }
    });

    $t->test('webhook retries report the attempt number and the failure reason', static function () use ($t, $setup, $hook): void {
        $ctx = $setup('webhook', $hook, [['status' => 500, 'body' => 'boom'], ['error' => 'Connection timed out'], ['status' => 200]]);
        ($ctx->notify)();

        $success = [];
        for ($i = 0; $i < 3; $i++) {
            $job = $ctx->queue->reserveNext();
            $result = $ctx->webhooks->deliverJob($job, json_decode($job['payload_json'], true));
            $success[] = $result['success'];
            if (!$result['success']) {
                $ctx->queue->fail((int) $job['id'], 'failed');
                $ctx->db->execute('UPDATE jobs SET available_at = ?', [gmdate('c')]); // skip backoff
            }
        }

        $t->assertSame([false, false, true], $success);
        $t->assertSame(['1', '2', '3'], array_map(static fn(int $i): ?string => $ctx->transport->header($i, 'X-Backlink-Attempt'), [0, 1, 2]));
        $rows = $ctx->db->fetchAll('SELECT attempt, response_excerpt FROM webhook_deliveries ORDER BY id');
        $t->assertSame([1, 2, 3], array_map('intval', array_column($rows, 'attempt')));
        $t->assertSame(['boom', 'Connection timed out'], array_slice(array_column($rows, 'response_excerpt'), 0, 2));
    });

    $t->test('notifications to internal addresses are blocked', static function () use ($t, $setup): void {
        $slack = $setup('slack', 'http://127.0.0.1/hook');
        ($slack->notify)();
        $t->assertSame([], $slack->transport->requests);

        $webhook = $setup('webhook', 'http://169.254.169.254/latest');
        ($webhook->notify)();
        $job = $webhook->queue->reserveNext();
        $result = $webhook->webhooks->deliverJob($job, json_decode($job['payload_json'], true));
        $t->assertSame(false, $result['success']);
        $t->assertSame([], $webhook->transport->requests);
    });
};
