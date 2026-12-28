<?php

declare(strict_types=1);

/**
 * Runs bin/worker.php of an installation for one job. Everything is real except GitHub: the address of the origin
 * and the answer about the latest release. Git still fetches from the local origin.
 *
 * Usage: php run_installed_worker.php <installation> <tag of the latest release>
 */

[, $installation, $latestTag] = $argv;
require_once $installation . '/bootstrap/app.php';

$updater = backlink_checker_app()->updater();
$runCommand = new ReflectionMethod($updater, 'executeCommand');
(new ReflectionProperty($updater, 'commandRunner'))->setValue(
    $updater,
    static fn (array $command, string $cwd): array => $command === ['git', 'remote', 'get-url', 'origin']
        ? ['exit_code' => 0, 'stdout' => "https://github.com/ercanatay/cybokron-backlink-checker.git\n", 'stderr' => '']
        : $runCommand->invoke($updater, $command, $cwd)
);
(new ReflectionProperty($updater, 'jsonFetcher'))->setValue(
    $updater,
    static fn (string $url): array => $url === 'https://api.github.com/repos/ercanatay/cybokron-backlink-checker/releases/latest'
        ? ['ok' => true, 'status' => 200, 'body' => ['tag_name' => $latestTag, 'html_url' => 'https://github.com/x', 'draft' => false, 'prerelease' => false], 'error' => null]
        : throw new RuntimeException('Unexpected request: ' . $url)
);

$argv = ['bin/worker.php', '1'];
require $installation . '/bin/worker.php';
