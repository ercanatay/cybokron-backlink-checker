#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap/app.php';

$command = strtolower((string) ($argv[1] ?? ''));
$id = (int) ($argv[2] ?? 0);
if (!in_array($command, ['list', 'pause', 'resume', 'delete'], true) || ($command !== 'list' && $id <= 0)) {
    fwrite(STDERR, "Usage: php bin/schedule.php list | pause <id> | resume <id> | delete <id>\n");
    exit(2);
}

$app = backlink_checker_app();
if ($command === 'list') {
    foreach ($app->db()->fetchAll('SELECT id, project_id, name, rrule, is_active, next_run_at FROM schedules ORDER BY id') as $row) {
        printf("#%d  project %d  %s  %s  next %s  %s\n", $row['id'], $row['project_id'], (int) $row['is_active'] === 1 ? 'active' : 'paused', $row['rrule'], $row['next_run_at'], json_encode($row['name'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    exit(0);
}

$done = $command === 'delete' ? $app->schedules()->delete($id) : $app->schedules()->setActive($id, $command === 'resume');
if (!$done) {
    fwrite(STDERR, "Schedule #{$id} does not exist.\n");
    exit(1);
}
$app->audit()->log(null, 'schedule.' . $command, 'schedule', (string) $id);
echo "Schedule #{$id}: {$command} done.\n";
