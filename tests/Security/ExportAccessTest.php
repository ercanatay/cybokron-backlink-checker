<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';

    $t->test('an export can only be downloaded by members of its project', static function () use ($t, $request): void {
        $dir = sys_get_temp_dir() . '/backlink_checker_exports_' . uniqid('', true);
        mkdir($dir);
        $file = $dir . '/scan_5_export_3.csv';
        file_put_contents($file, 'private rows');

        $download = static fn (string $path, int $memberOf): array => $request($path, [
            'session' => ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => []]],
            'env' => ['EXPORT_PATH' => $dir],
            'sql' => [
                "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (7, 'P', 'example.com', 1, '2026-01-01', '2026-01-01'), (8, 'Q', 'example.com', 1, '2026-01-01', '2026-01-01')",
                "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES ({$memberOf}, 1, 'viewer', '2026-01-01')",
                "INSERT INTO scans(id, project_id, requested_by, status, provider, root_domain, total_targets, processed_targets, correlation_id, created_at, updated_at) VALUES (5, 7, 1, 'completed', 'moz', 'example.com', 1, 1, 'c', '2026-01-01', '2026-01-01')",
                "INSERT INTO exports(id, scan_id, project_id, format, status, file_path, requested_by, created_at) VALUES (3, 5, 7, 'csv', 'ready', '{$file}', 1, '2026-01-01')",
            ],
        ]);

        try {
            foreach (['/exports/3', '/exports/3?project_id=7'] as $path) {
                $response = $download($path, 7);
                $t->assertSame([200, 'private rows'], [$response['status'], $response['body']], 'member ' . $path);

                $response = $download($path, 8);
                $t->assertSame(404, $response['status'], 'not a member ' . $path);
                $t->assertTrue(!str_contains($response['body'], 'private rows'), $path);
            }
        } finally {
            unlink($file);
            rmdir($dir);
        }
    });
};
