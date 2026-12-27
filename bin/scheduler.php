#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap/app.php';

$app = backlink_checker_app();
$summary = $app->schedules()->runDue($app->scans(), $app->logger());

try {
    $updaterJobId = $app->updater()->enqueuePeriodicCheckIfDue();
    $updaterMessage = $updaterJobId !== null ? ('updater check queued (job #' . $updaterJobId . ')') : 'updater check not queued';
} catch (Throwable $e) {
    $app->logger()->error('updater.check.not_queued', ['error' => $e->getMessage()]);
    $updaterMessage = 'updater check failed';
}

$failedMessage = $summary['failed'] > 0 ? ", {$summary['failed']} failed (see the log)" : '';
echo "Scheduler processed {$summary['processed']} schedule(s){$failedMessage}; {$updaterMessage}.\n";
