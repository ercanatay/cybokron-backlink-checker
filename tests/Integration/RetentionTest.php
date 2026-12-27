<?php

declare(strict_types=1);

use BacklinkChecker\Database\Database;
use BacklinkChecker\Services\ExportService;
use BacklinkChecker\Config\Config;
use BacklinkChecker\Support\PrivateFiles;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);
    $request = require $root . '/tests/Support/isolated_request.php';
    $user = static fn (array $roles): array => ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => $roles]];
    $mode = static function (string $path): string {
        clearstatcache();

        return sprintf('%04o', fileperms($path) & 0777);
    };

    /** An installation of its own: the cleanup also deletes backups next to the code. */
    $install = static function () use ($root): object {
        $ctx = new stdClass();
        $ctx->dir = sys_get_temp_dir() . '/backlink_checker_retention_' . uniqid('', true);
        mkdir($ctx->dir . '/data', 0755, true);
        mkdir($ctx->dir . '/storage/logs', 0755, true);
        exec('cp -R ' . implode(' ', array_map(static fn (string $part): string => escapeshellarg($root . '/' . $part), ['bin', 'bootstrap', 'src', 'migrations', 'resources', 'templates'])) . ' ' . escapeshellarg($ctx->dir));
        $ctx->run = static function (string $script, array $env = []) use ($ctx): string {
            $process = proc_open([PHP_BINARY, $ctx->dir . '/bin/' . $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + [
                'DB_PATH' => 'data/app.sqlite', 'LOG_PATH' => 'storage/logs/app.log', 'EXPORT_PATH' => 'storage/exports',
            ] + getenv());
            $output = (string) stream_get_contents($pipes[1]);
            $error = (string) stream_get_contents($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException($error);
            }

            return $output;
        };
        ($ctx->run)('migrate.php');
        $ctx->db = new Database($ctx->dir . '/data/app.sqlite');

        return $ctx;
    };
    $remove = static function (object $ctx): void {
        $ctx->db = null;
        exec('rm -rf ' . escapeshellarg($ctx->dir));
    };
    $daysAgo = static fn (int $days): string => gmdate('c', time() - $days * 86400);

    $t->test('the cleanup uses the days saved on the dashboard', static function () use ($t, $install, $remove, $daysAgo): void {
        $ctx = $install();
        $events = static function () use ($ctx, $daysAgo): void {
            $ctx->db->execute('DELETE FROM telemetry_events');
            foreach ([5, 20, 60, 200] as $days) {
                $ctx->db->execute('INSERT INTO telemetry_events(event_name, event_payload_json, created_at) VALUES (?, ?, ?)', ['d' . $days, '{}', $daysAgo($days)]);
            }
        };
        $clean = static function (array $env) use ($ctx, $events): array {
            $events();
            $result = json_decode(($ctx->run)('cleanup.php', $env), true, flags: JSON_THROW_ON_ERROR);

            return [$result['retention_days'], array_column($ctx->db->fetchAll('SELECT event_name FROM telemetry_events ORDER BY id'), 'event_name')];
        };
        $t->assertSame([90, ['d5', 'd20', 'd60']], $clean([]), 'default');
        $t->assertSame([30, ['d5', 'd20']], $clean(['RETENTION_DAYS' => '30']), 'environment without a saved value');

        $ctx->db->execute("INSERT INTO settings(key, value_json, updated_at) VALUES ('retention.days', '{\"days\":10}', '2026-01-01')");
        $t->assertSame([10, ['d5']], $clean(['RETENTION_DAYS' => '30']), 'saved value wins');
        $ctx->db->execute("UPDATE settings SET value_json = '{\"days\":365}' WHERE key = 'retention.days'");
        $t->assertSame([365, ['d5', 'd20', 'd60', 'd200']], $clean(['RETENTION_DAYS' => '30']), 'saved value wins when it is longer');
        $remove($ctx);
    });

    $t->test('the cleanup deletes old exports, backups, limits and finished jobs only', static function () use ($t, $install, $remove, $daysAgo): void {
        $ctx = $install();
        $now = gmdate('c');
        $ctx->db->pdo()->exec("INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '{$now}', '{$now}');"
            . "INSERT INTO scans(id, project_id, requested_by, status, provider, root_domain, total_targets, correlation_id, created_at, updated_at) VALUES (5, 7, 1, 'completed', 'moz', 'example.com', 1, 'c', '{$daysAgo(400)}', '{$daysAgo(400)}');"
            . "INSERT INTO rate_limits(key, window_started_at, hit_count) VALUES ('old', '{$daysAgo(2)}', 1), ('new', '{$now}', 1)");
        foreach (['queued' => 200, 'running' => 200, 'completed' => 200, 'dead' => 200] as $status => $days) {
            $ctx->db->execute('INSERT INTO jobs(type, payload_json, status, available_at, correlation_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)', ['x', '{}', $status, $now, 'c', $daysAgo($days), $now]);
        }

        mkdir($ctx->dir . '/storage/exports');
        $outside = $ctx->dir . '/outside.csv';
        touch($outside);
        foreach ([[1, 200, $ctx->dir . '/storage/exports/scan_5_export_1.csv'], [2, 1, $ctx->dir . '/storage/exports/scan_5_export_2.csv'], [3, 200, $outside]] as [$id, $days, $path]) {
            touch($path);
            $ctx->db->execute('INSERT INTO exports(id, scan_id, project_id, format, file_path, status, requested_by, created_at) VALUES (?, 5, 7, ?, ?, ?, 1, ?)', [$id, 'csv', $path, 'ready', $daysAgo($days)]);
        }
        $backups = $ctx->dir . '/storage/updater/backups';
        mkdir($backups, 0755, true);
        foreach ([1, 2, 3, 4, 5, 6, 200] as $days) {
            touch($backups . '/app.sqlite.' . $days . '.bak', time() - $days * 86400);
        }

        $deleted = json_decode(($ctx->run)('cleanup.php'), true)['deleted'];
        $t->assertSame([1, 2, 2, 2], [$deleted['rate_limits'], $deleted['exports'], $deleted['backups'], $deleted['jobs']]);
        $t->assertSame(['queued', 'running'], array_column($ctx->db->fetchAll('SELECT status FROM jobs ORDER BY id'), 'status'), 'waiting work stays');
        $t->assertSame([2], array_map('intval', array_column($ctx->db->fetchAll('SELECT id FROM exports'), 'id')));
        $t->assertSame([false, true, true], [is_file($ctx->dir . '/storage/exports/scan_5_export_1.csv'), is_file($ctx->dir . '/storage/exports/scan_5_export_2.csv'), is_file($outside)], 'never a file outside of the export folder');
        $t->assertSame(['app.sqlite.1.bak', 'app.sqlite.2.bak', 'app.sqlite.3.bak', 'app.sqlite.4.bak', 'app.sqlite.5.bak'], array_map('basename', glob($backups . '/*') ?: []));
        $t->assertSame(1, (int) $ctx->db->fetchOne('SELECT COUNT(*) AS c FROM scans')['c'], 'scans are not operational data');

        foreach (glob($backups . '/*') ?: [] as $file) {
            touch($file, time() - 300 * 86400);
        }
        ($ctx->run)('cleanup.php');
        $t->assertSame(1, count(glob($backups . '/*') ?: []), 'the last backup stays');
        $remove($ctx);
    });

    $t->test('data files are closed to other accounts, new and existing ones', static function () use ($t, $install, $remove, $mode): void {
        $ctx = $install();
        $paths = ['data/app.sqlite', 'data/app.sqlite-wal', 'storage/logs/app.log'];
        foreach ($paths as $path) {
            $t->assertSame('0600', $mode($ctx->dir . '/' . $path), 'new ' . $path);
        }
        foreach (['data', 'storage/logs'] as $folder) {
            $t->assertSame('0700', $mode($ctx->dir . '/' . $folder), $folder);
        }

        // Files of version 2.2.1 and older.
        foreach ($paths as $path) {
            chmod($ctx->dir . '/' . $path, 0644);
        }
        ($ctx->run)('cleanup.php');
        foreach ($paths as $path) {
            $t->assertSame('0600', $mode($ctx->dir . '/' . $path), 'existing ' . $path);
        }

        // The web server and the worker are different accounts of one group.
        chmod($ctx->dir . '/data', 0775);
        chmod($ctx->dir . '/data/app.sqlite', 0664);
        ($ctx->run)('cleanup.php');
        $t->assertSame(['0770', '0660'], [$mode($ctx->dir . '/data'), $mode($ctx->dir . '/data/app.sqlite')]);
        $t->assertSame('0755', $mode($ctx->dir . '/bootstrap'), 'code stays readable');
        $remove($ctx);

        $before = umask();
        $dir = sys_get_temp_dir() . '/backlink_checker_private_' . uniqid('', true);
        PrivateFiles::directory($dir . '/a');
        try {
            PrivateFiles::create(static fn () => throw new LogicException());
        } catch (LogicException) {
        }
        $t->assertSame([$before, '0700', '0700'], [umask(), $mode($dir), $mode($dir . '/a')], 'the mask is restored');
        rmdir($dir . '/a');
        rmdir($dir);
    });

    $t->test('an unchanged scan is exported once, in a private file', static function () use ($t, $install, $remove, $mode): void {
        $ctx = $install();
        $old = gmdate('c', time() - 100);
        $ctx->db->pdo()->exec("INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '{$old}', '{$old}');"
            . "INSERT INTO scans(id, project_id, requested_by, status, provider, root_domain, total_targets, correlation_id, created_at, updated_at) VALUES (5, 7, 1, 'completed', 'moz', 'example.com', 1, 'c', '{$old}', '{$old}')");
        $exports = new ExportService($ctx->db, new Config(['EXPORT_ABSOLUTE_PATH' => $ctx->dir . '/storage/exports']));
        $first = [];
        foreach (['csv', 'txt', 'json', 'xlsx'] as $format) {
            $first[$format] = $exports->requestExport(5, 7, 1, $format);
            $path = (string) $ctx->db->fetchOne('SELECT file_path FROM exports WHERE id = ?', [$first[$format]])['file_path'];
            $t->assertSame(['0600', '0700'], [$mode($path), $mode(dirname($path))], $format);
            $t->assertSame($first[$format], $exports->requestExport(5, 7, 1, $format), $format . ' again');
        }
        $t->assertSame(4, count(array_unique($first)));

        $ctx->db->execute('UPDATE scans SET updated_at = ?', [gmdate('c', time() + 1)]);
        $t->assertTrue($exports->requestExport(5, 7, 1, 'csv') > $first['csv'], 'the scan has new results');
        $ctx->db->execute('UPDATE scans SET updated_at = ?', [gmdate('c', time() - 90000)]);
        $ctx->db->execute('UPDATE exports SET created_at = ?', [gmdate('c', time() - 7200)]);
        $t->assertTrue($exports->requestExport(5, 7, 1, 'txt') > $first['txt'], 'an old file is not used again');
        $id = $exports->requestExport(5, 7, 1, 'json');
        unlink((string) $ctx->db->fetchOne('SELECT file_path FROM exports WHERE id = ?', [$id])['file_path']);
        $t->assertTrue($exports->requestExport(5, 7, 1, 'json') > $id, 'the file is gone');
        $remove($ctx);
    });

    $t->test('the settings form saves the days for the cleanup and refuses a wrong number', static function () use ($t, $request, $user): void {
        $query = "SELECT value_json FROM settings WHERE key = 'retention.days'";
        $save = static fn (array $post, array $roles = ['admin']): array => $request('/settings', ['method' => 'POST', 'session' => $user($roles), 'post' => $post + ['locale' => 'en-US'], 'query' => $query, 'env' => ['RETENTION_DAYS' => '45']]);
        $t->assertSame([['value_json' => '{"days":30}']], $save(['retention_days' => '30'])['rows']);
        foreach (['', '0', '-1', 'abc', '3651', '1e3'] as $value) {
            $response = $save(['retention_days' => $value]);
            $t->assertSame([302, [], 'error'], [$response['status'], $response['rows'], $response['session']['_flash']['type']], 'value ' . $value);
        }
        $t->assertSame([], $save(['retention_days' => '30'], ['editor'])['rows'], 'administrators only');

        $page = $request('/dashboard', ['session' => $user(['admin']), 'env' => ['RETENTION_DAYS' => '45']]);
        $t->assertTrue(str_contains($page['body'], 'name="retention_days" value="45"'), 'the form shows the value in use');
    });
};
