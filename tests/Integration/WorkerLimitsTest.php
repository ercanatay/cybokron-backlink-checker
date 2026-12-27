<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Domain\Url\LinkClassifier;
use BacklinkChecker\Domain\Url\UrlNormalizer;
use BacklinkChecker\Exceptions\ValidationException;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Providers\MetricsProviderInterface;
use BacklinkChecker\Services\BacklinkAnalyzerService;
use BacklinkChecker\Services\HttpClient;
use BacklinkChecker\Services\NotificationService;
use BacklinkChecker\Services\QueueService;
use BacklinkChecker\Services\ScanService;
use BacklinkChecker\Services\TelemetryService;
use BacklinkChecker\Tests\Support\FakeTransport;
use BacklinkChecker\Tests\TestRunner;

require_once dirname(__DIR__) . '/Support/FakeTransport.php';

return static function (TestRunner $t): void {
    /** @param (callable(Database, int): void)|null $onRequest Runs during each target; receives the number of the request */
    $setup = static function (array $config = [], ?callable $onRequest = null): object {
        $ctx = new stdClass();
        $ctx->path = sys_get_temp_dir() . '/backlink_checker_limits_' . uniqid('', true) . '.sqlite';
        $ctx->db = $db = new Database($ctx->path);
        (new Migrator($db, dirname(__DIR__, 2) . '/migrations', new JsonLogger(sys_get_temp_dir() . '/backlink_checker_test.log')))->migrate();
        $db->execute("INSERT INTO users(email, password_hash, display_name, created_at, updated_at) VALUES ('a@example.com', 'x', 'A', '2026-01-01', '2026-01-01')");
        $db->execute("INSERT INTO projects(name, root_domain, created_by, created_at, updated_at) VALUES ('P', 'example.com', 1, '2026-01-01', '2026-01-01'), ('Q', 'example.com', 1, '2026-01-01', '2026-01-01')");
        $db->execute("INSERT INTO notifications(project_id, event_type, channel, destination, created_by, created_at, updated_at) VALUES (1, 'scan.completed', 'webhook', 'https://hooks.example/', 1, '2026-01-01', '2026-01-01')");
        $ctx->requests = 0;
        $transport = static function (array $options) use ($ctx, $db, $onRequest): array {
            $ctx->requests++;
            if ($onRequest !== null) {
                $onRequest($db, $ctx->requests);
            }

            return (new FakeTransport([['body' => '<a href="https://example.com/">x</a>']]))($options);
        };
        $config = new Config($config + ['QUEUE_MAX_ATTEMPTS' => 3, 'SCAN_MAX_CONCURRENCY' => 2]);
        $ctx->queue = new QueueService($db, $config);
        $http = new HttpClient($config, $transport);
        $provider = new class implements MetricsProviderInterface {
            public function fetchMetrics(array $urls): array { return []; }
            public function healthcheck(): array { return []; }
        };
        $normalizer = new UrlNormalizer();
        $ctx->scans = new ScanService($db, $config, $normalizer, $ctx->queue, new BacklinkAnalyzerService($http, $normalizer, new LinkClassifier()), $provider, new NotificationService($db, $config, $http, $ctx->queue), new TelemetryService($config, $db));
        $ctx->create = static fn (int $targets, int $project = 1): int => $ctx->scans->createScan($project, 1, 'example.com', array_map(static fn (int $i): string => 'https://' . FakeTransport::HOST . '/' . $i, range(1, $targets)));

        return $ctx;
    };
    $age = static fn (Database $db, int $seconds): bool => $db->execute('UPDATE jobs SET locked_at = ? WHERE status = ?', [gmdate('c', time() - $seconds), 'running']);

    $t->test('a job of a dead worker is taken back, and given up after the last attempt', static function () use ($t, $setup, $age): void {
        $ctx = $setup();
        $ctx->queue->enqueue('scan.run', ['scan_id' => 1]);
        foreach ([1, 2, 3] as $attempt) {
            $t->assertSame('running', $ctx->queue->reserveNext()['status'] ?? null, 'attempt ' . $attempt);
            $age($ctx->db, 890);
            $t->assertSame([], $ctx->queue->recoverStale());
            $t->assertSame(null, $ctx->queue->reserveNext(), 'a job in work is left alone');
            $age($ctx->db, 910);
            $dead = $ctx->queue->recoverStale();
            $t->assertSame($attempt === 3 ? 1 : 0, count($dead));
        }
        $row = $ctx->db->fetchOne('SELECT status, attempts FROM jobs');
        $t->assertSame(['dead', 3], [$row['status'], (int) $row['attempts']]);
        $t->assertSame(null, $ctx->queue->reserveNext());
    });

    $t->test('the heartbeat keeps a long scan with its worker', static function () use ($t, $setup, $age): void {
        $ctx = $setup();
        $scanId = ($ctx->create)(3);
        $job = $ctx->queue->reserveNext();
        $beats = 0;
        $ctx->scans->processScan($scanId, static function () use ($ctx, $job, $age, &$beats, $t): void {
            $age($ctx->db, 5000);
            $ctx->queue->touch((int) $job['id']);
            $t->assertSame([], $ctx->queue->recoverStale());
            $beats++;
        });
        $t->assertSame(3, $beats);
        $t->assertSame('running', $ctx->db->fetchOne('SELECT status FROM jobs WHERE id = ?', [$job['id']])['status']);
    });

    $t->test('an interrupted updater job is never repeated and does not block the next one', static function () use ($t, $setup, $age): void {
        $ctx = $setup();
        $ctx->queue->enqueue('updater.apply', []);
        $ctx->queue->reserveNext();
        $age($ctx->db, 910);
        $t->assertSame(1, count($ctx->queue->recoverStale()));
        $t->assertSame('dead', $ctx->db->fetchOne('SELECT status FROM jobs')['status']);
    });

    $t->test('a repeated scan continues with the open targets', static function () use ($t, $setup): void {
        $ctx = $setup([], static function (Database $db, int $request): void {
            if ($request === 4) {
                throw new RuntimeException('worker problem');
            }
        });
        $scanId = ($ctx->create)(5);
        try {
            $ctx->scans->processScan($scanId);
        } catch (RuntimeException) {
        }
        $scan = $ctx->scans->findScan($scanId);
        $t->assertSame(['failed', 2], [$scan['status'], (int) $scan['processed_targets']]);

        $ctx->scans->processScan($scanId);
        $scan = $ctx->scans->findScan($scanId);
        $t->assertSame(['completed', 5], [$scan['status'], (int) $scan['processed_targets']]);
        $t->assertSame(5, count($ctx->scans->results($scanId)), 'no result is stored twice');

        $ctx->scans->processScan($scanId);
        $t->assertSame(7, $ctx->requests, 'a finished scan is not repeated');
    });

    $t->test('a scan stops at its time limit and keeps its results', static function () use ($t, $setup): void {
        $ctx = $setup(['SCAN_MAX_DURATION_SECONDS' => 1], static fn () => usleep(400_000));
        $scanId = ($ctx->create)(20);
        $ctx->scans->processScan($scanId);
        $scan = $ctx->scans->findScan($scanId);
        $t->assertSame(['failed', 'Stopped after the time limit of 1 seconds'], [$scan['status'], $scan['error_summary']]);
        $t->assertTrue($ctx->requests >= 1 && $ctx->requests < 6, 'requests: ' . $ctx->requests);
        $t->assertSame($ctx->requests, count($ctx->scans->results($scanId)));
        $t->assertSame(0, (int) $ctx->db->fetchOne("SELECT COUNT(*) AS c FROM jobs WHERE type = 'webhook.deliver'")['c'], 'no completion message');
    });

    $t->test('a scan cancelled during its last target stays cancelled', static function () use ($t, $setup): void {
        $ctx = $setup([], static function (Database $db, int $request): void {
            if ($request === 2) {
                $db->execute("UPDATE scans SET status = 'cancelled'");
            }
        });
        $scanId = ($ctx->create)(2);
        $ctx->scans->processScan($scanId);
        $t->assertSame('cancelled', $ctx->scans->findScan($scanId)['status']);
        $t->assertSame(0, (int) $ctx->db->fetchOne("SELECT COUNT(*) AS c FROM jobs WHERE type = 'webhook.deliver'")['c']);
    });

    $t->test('a project has a limited number of unfinished scans', static function () use ($t, $setup): void {
        $ctx = $setup(['SCAN_MAX_ACTIVE_PER_PROJECT' => 2]);
        $first = ($ctx->create)(1);
        ($ctx->create)(1);
        try {
            ($ctx->create)(1);
            $t->assertTrue(false, 'third scan is accepted');
        } catch (ValidationException $e) {
            $t->assertSame('validation.active_scans', $e->details()['message_key']);
        }
        $t->assertTrue(($ctx->create)(1, 2) > 0, 'other projects are not affected');
        $ctx->scans->cancelScan($first);
        $t->assertTrue(($ctx->create)(1) > 0, 'a finished scan frees its place');
    });

    $t->test('the worker fails the scan of a job it gives up', static function () use ($t, $setup, $age): void {
        $ctx = $setup();
        $scanId = ($ctx->create)(1);
        $ctx->queue->reserveNext();
        $ctx->db->execute("UPDATE jobs SET attempts = 2");
        $ctx->db->execute("UPDATE scans SET status = 'running'");
        $age($ctx->db, 910);
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/worker.php', '1'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['DB_PATH' => $ctx->path] + getenv());
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $t->assertSame(0, proc_close($process), $output);
        $scan = $ctx->scans->findScan($scanId);
        $t->assertSame(['failed', 'The worker stopped before the job was finished'], [$scan['status'], $scan['error_summary']]);
    });
};
