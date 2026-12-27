<?php

declare(strict_types=1);

use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Exceptions\ValidationException;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Services\ScheduleService;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $setup = static function (): object {
        $ctx = new stdClass();
        $dir = sys_get_temp_dir() . '/backlink_checker_scheduler_' . uniqid('', true);
        $ctx->db = $db = new Database($dir . '/app.sqlite');
        (new Migrator($db, dirname(__DIR__, 2) . '/migrations', new JsonLogger($dir . '/app.log')))->migrate();
        $db->execute("INSERT INTO users(email, password_hash, display_name, created_at, updated_at) VALUES ('a@example.com', 'x', 'A', '2026-01-01', '2026-01-01')");
        $db->execute("INSERT INTO projects(name, root_domain, created_by, created_at, updated_at) VALUES ('P', 'example.com', 1, '2026-01-01', '2026-01-01'), ('Q', 'example.com', 1, '2026-01-01', '2026-01-01')");
        $db->execute("INSERT INTO settings(key, value_json, updated_at) VALUES ('updater.config', '{\"enabled\":false}', '2026-01-01')");
        // Rows as older versions stored them, without any check.
        $ctx->add = static function (int $project, string $targets, string $timezone = 'UTC', string $rrule = 'FREQ=HOURLY;INTERVAL=2', string $due = '2026-01-01T00:00:00+00:00') use ($db): int {
            $db->execute(
                'INSERT INTO schedules(project_id, name, root_domain, targets_json, rrule, timezone, next_run_at, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)',
                [$project, 'S', 'example.com', $targets, $rrule, $timezone, $due, '2026-01-01', '2026-01-01']
            );

            return $db->lastInsertId();
        };
        $ctx->bin = static function (string ...$command) use ($dir): array {
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/' . array_shift($command), ...$command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['DB_PATH' => $dir . '/app.sqlite', 'LOG_PATH' => $dir . '/app.log'] + getenv());
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

            return [proc_close($process), $output];
        };
        $ctx->log = static fn (): string => (string) file_get_contents($dir . '/app.log');

        return $ctx;
    };
    $good = '["https://example.org/a"]';

    $t->test('a broken schedule does not stop the schedules after it', static function () use ($t, $setup, $good): void {
        $ctx = $setup();
        $tooMany = (string) json_encode(array_map(static fn (int $i): string => 'https://example.org/' . $i, range(1, 501)));
        $broken = [($ctx->add)(1, '[]'), ($ctx->add)(1, $tooMany), ($ctx->add)(1, '{'), ($ctx->add)(1, '[["x"]]'), ($ctx->add)(1, $good, 'Mars/Base')];
        $fine = ($ctx->add)(2, $good, 'UTC', 'FREQ=HOURLY;INTERVAL=2', '2026-02-01T00:00:00+00:00');

        [$exitCode, $output] = ($ctx->bin)('scheduler.php');
        $t->assertSame(0, $exitCode, $output);
        $t->assertTrue(str_contains($output, 'processed 1 schedule(s), 5 failed'), $output);
        $t->assertSame([['project_id' => 2]], $ctx->db->fetchAll('SELECT project_id FROM scans'));

        foreach ($broken as $id) {
            $runs = $ctx->db->fetchAll('SELECT scan_id, status, error_message FROM schedule_runs WHERE schedule_id = ?', [$id]);
            $t->assertSame([null, 'failed'], [$runs[0]['scan_id'], $runs[0]['status']]);
            $t->assertTrue($runs[0]['error_message'] !== '');
        }
        $t->assertSame('scheduled', $ctx->db->fetchOne('SELECT status FROM schedule_runs WHERE schedule_id = ?', [$fine])['status']);
        $t->assertSame(5, substr_count(($ctx->log)(), 'schedule.run.failed'));
        $t->assertSame([], (new ScheduleService($ctx->db))->dueSchedules(), 'nothing is due any more');
        $t->assertSame(0, (int) $ctx->db->fetchOne('SELECT is_active FROM schedules WHERE id = ?', [$broken[4]])['is_active'], 'no next run without a time zone');

        [$exitCode, $output] = ($ctx->bin)('scheduler.php');
        $t->assertSame(0, $exitCode, $output);
        $t->assertSame(1, (int) $ctx->db->fetchOne('SELECT COUNT(*) AS c FROM scans')['c']);
    });

    $t->test('a schedule is paused after five failures in a row and can be managed', static function () use ($t, $setup): void {
        $ctx = $setup();
        $id = ($ctx->add)(1, '[]');
        $active = static fn (): int => (int) ($ctx->db->fetchOne('SELECT is_active FROM schedules WHERE id = ?', [$id])['is_active'] ?? -1);
        for ($run = 1; $run <= 5; $run++) {
            $t->assertSame(1, $active(), 'before run ' . $run);
            $ctx->db->execute("UPDATE schedules SET next_run_at = '2026-01-01T00:00:00+00:00'");
            ($ctx->bin)('scheduler.php');
        }
        $t->assertSame(0, $active());
        $t->assertTrue(str_contains(($ctx->log)(), 'schedule.paused'));

        $t->assertTrue(str_contains(($ctx->bin)('schedule.php', 'list')[1], '#1  project 1  paused'));
        $t->assertSame(0, ($ctx->bin)('schedule.php', 'resume', '1')[0]);
        $t->assertSame(1, $active());
        $t->assertTrue($ctx->db->fetchOne('SELECT next_run_at FROM schedules')['next_run_at'] > gmdate('c'), 'the next run is in the future');
        $t->assertSame(0, ($ctx->bin)('schedule.php', 'delete', '1')[0]);
        $t->assertSame(-1, $active());
        $t->assertSame(1, ($ctx->bin)('schedule.php', 'pause', '1')[0], 'unknown schedule');
        $t->assertSame(2, ($ctx->bin)('schedule.php', 'drop', '1')[0], 'unknown command');
    });

    $t->test('a busy project skips the run without a penalty', static function () use ($t, $setup, $good): void {
        $ctx = $setup();
        for ($i = 0; $i < 10; $i++) {
            $ctx->db->execute("INSERT INTO scans(project_id, requested_by, status, provider, root_domain, total_targets, correlation_id, created_at, updated_at) VALUES (1, 1, 'queued', 'moz', 'example.com', 1, 'c', '2026-01-01', '2026-01-01')");
        }
        $id = ($ctx->add)(1, $good);
        for ($run = 0; $run < 6; $run++) {
            $ctx->db->execute("UPDATE schedules SET next_run_at = '2026-01-01T00:00:00+00:00'");
            ($ctx->bin)('scheduler.php');
        }
        $t->assertSame([['status' => 'skipped', 'c' => 6]], $ctx->db->fetchAll('SELECT status, COUNT(*) AS c FROM schedule_runs WHERE schedule_id = ? GROUP BY status', [$id]));
        $t->assertSame(1, (int) $ctx->db->fetchOne('SELECT is_active FROM schedules')['is_active']);
    });

    $t->test('a new schedule is checked like a scan', static function () use ($t, $setup): void {
        $ctx = $setup();
        $service = new ScheduleService($ctx->db);
        $url = ['https://example.org/a'];
        $rejected = [
            ['validation.urls_required', 'example.com', ['', ' '], 'FREQ=HOURLY', 'UTC'],
            ['validation.urls_limit', 'example.com', array_map(static fn (int $i): string => 'https://example.org/' . $i, range(1, 501)), 'FREQ=HOURLY', 'UTC'],
            ['validation.root_domain', ' ', $url, 'FREQ=HOURLY', 'UTC'],
        ];
        foreach (['Mars/Base', '', "UT\0C", '<b>'] as $timezone) {
            $rejected[] = ['validation.timezone', 'example.com', $url, 'FREQ=HOURLY', $timezone];
        }
        foreach (['', 'FREQ=DAILY', 'XFREQ=HOURLY', 'FREQ=HOURLY;INTERVAL=0', 'FREQ=HOURLY;INTERVAL=-1', 'FREQ=HOURLY;INTERVAL=99999999999999999999', 'FREQ=HOURLY;INTERVAL=2X', 'FREQ=WEEKLY', 'FREQ=WEEKLY;BYDAY=', 'FREQ=WEEKLY;BYDAY=XX', 'FREQ=WEEKLY;BYDAY=MO;BYHOUR=24', 'FREQ=WEEKLY;BYDAY=MO;BYMINUTE=60'] as $rrule) {
            $rejected[] = ['validation.rrule', 'example.com', $url, $rrule, 'UTC'];
        }
        foreach ($rejected as [$key, $domain, $targets, $rrule, $timezone]) {
            $actual = null;
            try {
                $service->create(1, 1, 'S', $domain, $targets, $rrule, $timezone);
            } catch (ValidationException $e) {
                $actual = $e->details()['message_key'];
            }
            $t->assertSame($key, $actual, $rrule . ' ' . $timezone);
        }
        $t->assertSame(0, (int) $ctx->db->fetchOne('SELECT COUNT(*) AS c FROM schedules')['c']);

        foreach (['freq=hourly;interval=24', 'FREQ=WEEKLY;BYDAY=MO,FR;BYHOUR=0;BYMINUTE=59;', 'FREQ=HOURLY;INTERVAL=8760'] as $rrule) {
            $t->assertTrue($service->create(1, 1, 'S', 'https://Example.com/x', $url, $rrule, 'Europe/Istanbul') > 0, $rrule);
        }
        $t->assertSame('example.com', $ctx->db->fetchOne('SELECT root_domain FROM schedules')['root_domain']);
    });
};
