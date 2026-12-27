#!/usr/bin/env php
<?php

declare(strict_types=1);

use BacklinkChecker\Support\ViewFormatter;

require_once __DIR__ . '/../bootstrap/app.php';

const USAGE = <<<'TEXT'
Usage: php bin/notification.php <command>
  list                  Notifications of all projects and how their webhooks are signed
  rotate-secret <id>    New random secret for a webhook; prints it once
  delete <id>

TEXT;

$command = strtolower((string) ($argv[1] ?? ''));
$id = (int) ($argv[2] ?? 0);
if (!in_array($command, ['list', 'rotate-secret', 'delete'], true) || ($command !== 'list' && $id <= 0)) {
    fwrite(STDERR, USAGE);
    exit(2);
}

$app = backlink_checker_app();
if ($command === 'list') {
    foreach ($app->db()->fetchAll('SELECT * FROM notifications ORDER BY id') as $row) {
        $signature = $row['channel'] === 'webhook' ? '  signed with ' . $app->webhooks()->secretSource($row) : '';
        printf("#%d  project %d  %s  %s%s\n", $row['id'], $row['project_id'], $row['channel'], ViewFormatter::maskDestination((string) $row['destination']), $signature);
    }
    exit(0);
}

if ($command === 'rotate-secret') {
    $secret = $app->projects()->rotateWebhookSecret($id);
    if ($secret === null) {
        fwrite(STDERR, "There is no webhook #{$id}.\n");
        exit(1);
    }
    echo "New secret of webhook #{$id}, give it to the receiver now: {$secret}\n";
} elseif (!$app->projects()->deleteNotification($id)) {
    fwrite(STDERR, "Notification #{$id} does not exist.\n");
    exit(1);
} else {
    echo "Notification #{$id} deleted.\n";
}

$app->audit()->log(null, 'notification.' . $command, 'notification', (string) $id);
