<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Domain\Url\UrlNormalizer;
use BacklinkChecker\Exceptions\ValidationException;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Services\HttpClient;
use BacklinkChecker\Services\NotificationService;
use BacklinkChecker\Services\ProjectService;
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
    $setup = static function (string $channel, string $destination, array $responses = [], ?string $secret = null, string $globalSecret = 'global-secret', array $settings = []): object {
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

        $config = new Config($settings + [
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

    // Whether a request has the signature of version 2 for this secret, and no other one.
    $isSignedWith = static function (FakeTransport $transport, int $request, string $secret): bool {
        $delivery = $transport->header($request, 'X-Backlink-Delivery');
        $body = $transport->requests[$request][CURLOPT_POSTFIELDS];

        return $transport->header($request, 'X-Backlink-Signature') === null
            && preg_match('/^t=(\d+),v2=([0-9a-f]{64})$/D', (string) $transport->header($request, 'X-Backlink-Signature-V2'), $match) === 1
            && hash_equals(hash_hmac('sha256', $match[1] . '.' . $delivery . '.' . $body, $secret), $match[2]);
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

    $t->test('webhook is queued, signed and logged', static function () use ($t, $setup, $hook, $isSignedWith): void {
        foreach (['project-secret' => 'project-secret', '' => 'global-secret'] as $secret => $expectedSecret) {
            $ctx = $setup('webhook', $hook, [['status' => 204]], $secret);
            ($ctx->notify)();
            $t->assertSame([], $ctx->transport->requests, 'delivery must happen in the worker');

            $job = $ctx->queue->reserveNext();
            $t->assertSame('webhook.deliver', $job['type']);
            $result = $ctx->webhooks->deliverJob($job, json_decode($job['payload_json'], true));

            $t->assertTrue($result['success']);
            $t->assertTrue($isSignedWith($ctx->transport, 0, $expectedSecret));
            $t->assertSame('scan.completed', $ctx->transport->header(0, 'X-Backlink-Event'));
            $t->assertSame('1', $ctx->transport->header(0, 'X-Backlink-Attempt'));

            $row = $ctx->db->fetchOne('SELECT * FROM webhook_deliveries');
            $t->assertSame([204, 1, 1], [(int) $row['status_code'], (int) $row['success'], (int) $row['attempt']]);
        }
    });

    $t->test('the signature without protection against repeated requests is only sent on demand', static function () use ($t, $setup, $hook): void {
        foreach ([[[], false], [['WEBHOOK_LEGACY_SIGNATURE' => 'false'], false], [['WEBHOOK_LEGACY_SIGNATURE' => ''], false], [['WEBHOOK_LEGACY_SIGNATURE' => 'true'], true]] as [$settings, $isSent]) {
            foreach (['project-secret-16', ''] as $secret) {
                $ctx = $setup('webhook', $hook, [['status' => 204], ['status' => 204]], $secret, 'global-secret', $settings);
                ($ctx->notify)();
                $job = $ctx->queue->reserveNext();
                $ctx->webhooks->deliverJob($job, json_decode($job['payload_json'], true));
                $ctx->webhooks->deliver(['id' => 0, 'destination' => $hook, 'secret' => 'project-secret-16'], ['event' => 'webhook.test']);
                foreach ([$secret ?: 'global-secret', 'project-secret-16'] as $request => $used) {
                    $expected = $isSent ? hash_hmac('sha256', $ctx->transport->requests[$request][CURLOPT_POSTFIELDS], $used) : null;
                    $t->assertSame($expected, $ctx->transport->header($request, 'X-Backlink-Signature'), json_encode($settings) . ' request ' . $request);
                    $t->assertTrue($ctx->transport->header($request, 'X-Backlink-Signature-V2') !== null);
                }
            }
        }

        // Without a line in .env, too.
        $t->assertSame(false, Config::build('/tmp')->bool('WEBHOOK_LEGACY_SIGNATURE', true));
    });

    $t->test('signature version 2 covers the time and the delivery', static function () use ($t, $setup, $hook): void {
        $ctx = $setup('webhook', $hook, [['status' => 500], ['status' => 204], ['status' => 204]], 'project-secret-16');
        ($ctx->notify)();
        $deliver = static function () use ($ctx): void {
            $job = $ctx->queue->reserveNext();
            if (!$ctx->webhooks->deliverJob($job, json_decode($job['payload_json'], true))['success']) {
                $ctx->queue->fail((int) $job['id'], 'failed');
                $ctx->db->execute('UPDATE jobs SET available_at = ?', [gmdate('c')]);
            } else {
                $ctx->queue->complete((int) $job['id']);
            }
        };
        $deliver();
        $deliver();
        ($ctx->notify)();
        $deliver();

        // What docs/API.md tells a receiver to do.
        $accept = static function (int $request, string $secret, ?string $delivery = null, ?int $now = null) use ($ctx): bool {
            $delivery ??= $ctx->transport->header($request, 'X-Backlink-Delivery');
            $body = $ctx->transport->requests[$request][CURLOPT_POSTFIELDS];

            return preg_match('/^t=(\d+),v2=([0-9a-f]{64})$/D', (string) $ctx->transport->header($request, 'X-Backlink-Signature-V2'), $match) === 1
                && abs(($now ?? time()) - (int) $match[1]) <= 300
                && hash_equals(hash_hmac('sha256', $match[1] . '.' . $delivery . '.' . $body, $secret), $match[2]);
        };
        foreach ([0, 1, 2] as $request) {
            $t->assertSame([true, false, false, false], [
                $accept($request, 'project-secret-16'),
                $accept($request, 'global-secret'),
                $accept($request, 'project-secret-16', 'another-delivery'),
                $accept($request, 'project-secret-16', null, time() + 301),
            ], 'request ' . $request);
        }
        $ids = array_map(static fn (int $i): ?string => $ctx->transport->header($i, 'X-Backlink-Delivery'), [0, 1, 2]);
        $t->assertTrue($ids[0] !== null && $ids[0] === $ids[1] && $ids[1] !== $ids[2], 'a repeated attempt keeps its id, the next event has another one');
    });

    $t->test('every new webhook gets a secret of its own', static function () use ($t, $setup, $hook, $isSignedWith): void {
        $ctx = $setup('email', 'a@example.com');
        $projects = new ProjectService($ctx->db, new UrlNormalizer());
        $ctx->db->execute("INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (2, 'Q', 'example.com', 1, '2026-01-01', '2026-01-01')");
        $first = $projects->addNotification(1, 1, 'webhook', $hook);
        $second = $projects->addNotification(2, 1, 'webhook', $hook);
        $own = $projects->addNotification(1, 1, 'webhook', $hook, 'sixteen-letters-');
        $t->assertTrue(preg_match('/^whsec_[0-9a-f]{48}$/D', (string) $first['new_secret']) === 1 && $first['new_secret'] !== $second['new_secret']);
        $t->assertSame(null, $own['new_secret']);
        $t->assertSame(null, $projects->addNotification(1, 1, 'slack', $hook, 'unused')['new_secret']);
        foreach (['short', 'change_webhook_secret'] as $weak) {
            try {
                $projects->addNotification(1, 1, 'webhook', $hook, $weak);
                $t->assertTrue(false, $weak . ' was accepted');
            } catch (ValidationException $e) {
                $t->assertSame('validation.secret', $e->details()['message_key']);
            }
        }

        // The same body for both projects.
        $transport = new FakeTransport([['status' => 204], ['status' => 204]]);
        $webhooks = new WebhookService(new HttpClient(new Config([]), $transport), $ctx->db, new Config(['WEBHOOK_SIGNING_SECRET' => 'global-secret']));
        foreach ([$first, $second] as $notification) {
            $webhooks->deliver((array) $ctx->db->fetchOne('SELECT * FROM notifications WHERE id = ?', [$notification['id']]), ['event' => 'x']);
        }
        foreach ([$first, $second] as $request => $notification) {
            $other = $request === 0 ? $second : $first;
            $t->assertSame([true, false], [$isSignedWith($transport, $request, $notification['new_secret']), $isSignedWith($transport, $request, $other['new_secret'])]);
        }

        $rotated = $projects->rotateWebhookSecret($first['id']);
        $t->assertTrue($rotated !== null && $rotated !== $first['new_secret']);
        $t->assertSame($rotated, $ctx->db->fetchOne('SELECT secret FROM notifications WHERE id = ?', [$first['id']])['secret']);
        $t->assertSame([null, null], [$projects->rotateWebhookSecret(1), $projects->rotateWebhookSecret(99)], 'email and unknown id');
        $t->assertSame([true, false], [$projects->deleteNotification($first['id']), $projects->deleteNotification($first['id'])]);
    });

    $t->test('a webhook test never uses the shared secret', static function () use ($t, $setup, $hook, $isSignedWith): void {
        $ctx = $setup('webhook', $hook, [['status' => 204], ['status' => 204]]);
        $ctx->webhooks->deliver(['id' => 0, 'destination' => $hook, 'secret' => ''], ['event' => 'webhook.test']);
        $ctx->webhooks->deliver(['id' => 0, 'destination' => $hook, 'secret' => 'own'], ['event' => 'webhook.test']);
        $t->assertSame([null, null], [$ctx->transport->header(0, 'X-Backlink-Signature'), $ctx->transport->header(0, 'X-Backlink-Signature-V2')]);
        $t->assertTrue($isSignedWith($ctx->transport, 1, 'own'));
    });

    $t->test('webhook is not signed with an empty or published secret', static function () use ($t, $setup, $hook, $isSignedWith): void {
        foreach ([['', '', null], [null, 'change_webhook_secret', null], ['change_webhook_secret', 'global-secret', null], ['own', '', 'own']] as [$secret, $global, $expected]) {
            $ctx = $setup('webhook', $hook, [['status' => 204]], $secret, $global);
            ($ctx->notify)();
            $job = $ctx->queue->reserveNext();
            $t->assertTrue($ctx->webhooks->deliverJob($job, json_decode($job['payload_json'], true))['success']);
            if ($expected === null) {
                $t->assertSame([null, null], [$ctx->transport->header(0, 'X-Backlink-Signature'), $ctx->transport->header(0, 'X-Backlink-Signature-V2')]);
            } else {
                $t->assertTrue($isSignedWith($ctx->transport, 0, $expected));
            }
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
