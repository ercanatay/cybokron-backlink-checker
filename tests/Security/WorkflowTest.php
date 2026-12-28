<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $t->test('workflows run pinned actions with read access only', static function () use ($t): void {
        $files = glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml') ?: [];
        $t->assertTrue($files !== []);
        foreach ($files as $file) {
            $workflow = (string) file_get_contents($file);
            preg_match_all('/^\s*(?:- )?uses:\s*(.+)$/m', $workflow, $actions);
            $t->assertTrue($actions[1] !== []);
            foreach ($actions[1] as $action) {
                $t->assertSame(1, preg_match('~^[\w.-]+/[\w./-]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$~', $action), $action);
            }
            $t->assertSame(1, preg_match('/^permissions:\n  contents: read\n\n/m', $workflow), 'read access');
            $t->assertSame(1, substr_count($workflow, 'permissions:'), 'no job asks for more');
            $t->assertSame(substr_count($workflow, 'actions/checkout@'), substr_count($workflow, 'persist-credentials: false'));
            $t->assertTrue(!str_contains($workflow, 'pull_request_target') && !str_contains($workflow, 'secrets.'));
        }
    });

    $t->test('Dependabot looks for updates of everything the project uses every week', static function () use ($t): void {
        $root = dirname(__DIR__, 2);
        $config = (string) file_get_contents($root . '/.github/dependabot.yml');
        preg_match_all('~^  - package-ecosystem: ([\w-]+)\n    directory: /\n    schedule:\n      interval: weekly$~m', $config, $entries);
        $t->assertSame(substr_count($config, 'package-ecosystem:'), count($entries[1]), 'every entry is weekly');

        // An entry without its file makes Dependabot fail, a file without an entry gets old.
        $manifests = ['github-actions' => '.github/workflows/ci.yml', 'docker' => 'Dockerfile', 'docker-compose' => 'docker-compose.yml', 'composer' => 'composer.json', 'npm' => 'package.json'];
        $t->assertSame(array_keys(array_filter($manifests, static fn (string $file): bool => is_file($root . '/' . $file))), $entries[1]);
    });
};
