<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap/autoload.php';
require_once __DIR__ . '/TestRunner.php';

use BacklinkChecker\Tests\TestRunner;

// Isolate the suite from a local .env: EnvLoader never overrides defined variables.
$sandbox = sys_get_temp_dir() . '/backlink_checker_suite_' . getmypid();
foreach ([
    'DB_PATH' => $sandbox . '/app.sqlite',
    'LOG_PATH' => $sandbox . '/app.log',
    'EXPORT_PATH' => $sandbox . '/exports',
    'MOZ_ACCESS_ID' => '',
    'MOZ_SECRET_KEY' => '',
    'SLACK_WEBHOOK_URL' => '',
    'SECURITY_FORCE_HTTPS' => 'false',
    'BOOTSTRAP_ADMIN_EMAIL' => 'admin@example.com',
    'BOOTSTRAP_ADMIN_PASSWORD' => 'test-only-password',
] as $key => $value) {
    $_ENV[$key] = $value;
    putenv($key . '=' . $value);
}

$runner = new TestRunner();
$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__));
foreach ($iterator as $item) {
    if (!$item instanceof SplFileInfo || !$item->isFile()) {
        continue;
    }
    if (str_ends_with($item->getFilename(), 'Test.php')) {
        $files[] = $item->getPathname();
    }
}
sort($files);

foreach ($files as $file) {
    $register = require $file;
    if (is_callable($register)) {
        $register($runner);
    }
}

$totals = $runner->totals();
echo "\nTotal passed: {$totals['passed']}\n";
echo "Total failed: {$totals['failed']}\n";

exit($totals['failed'] > 0 ? 1 : 0);
