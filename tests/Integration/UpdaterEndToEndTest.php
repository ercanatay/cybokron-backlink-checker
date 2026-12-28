<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

/**
 * The whole update of a real installation: this project as release 9.0.0 in a bare repository, a clone of it, the confirmation
 * on the dashboard, the worker, the migrations and the command line tools. Only GitHub's answers are pretended.
 */
return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';

    $setup = static function () use ($root): object {
        $ctx = new stdClass();
        $dir = sys_get_temp_dir() . '/backlink_checker_e2e_' . uniqid('', true);
        $ctx->work = $dir . '/work';
        $ctx->app = $dir . '/app';
        mkdir($ctx->work, 0775, true);
        $ctx->env = [
            'DB_PATH' => $ctx->app . '/data/app.sqlite',
            'LOG_PATH' => $ctx->app . '/storage/logs/app.log',
            'EXPORT_PATH' => $ctx->app . '/storage/exports',
        ];
        $ctx->run = static function (array $command, ?string $cwd = null) use ($ctx): array {
            $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $cwd ?? $ctx->app, $ctx->env + getenv());
            $output = trim((string) stream_get_contents($pipes[1]));

            return [proc_close($process), $output];
        };
        $ctx->git = static function (string $cwd, string ...$arguments) use ($ctx): string {
            [$exitCode, $output] = ($ctx->run)(['git', '-c', 'user.name=T', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false', '-c', 'init.defaultBranch=main', ...$arguments], $cwd);

            return $exitCode === 0 ? $output : throw new RuntimeException(implode(' ', $arguments) . ': ' . $output);
        };
        // A commit on the remote branch, with a release tag if there is a version.
        $ctx->publish = static function (string $message, array $files = [], ?string $tag = null) use ($ctx): string {
            foreach ($files + ['CHANGE' => $message] as $name => $content) {
                file_put_contents($ctx->work . '/' . $name, $content);
            }
            ($ctx->git)($ctx->work, 'add', '-A');
            ($ctx->git)($ctx->work, 'commit', '-q', '-m', $message);
            $tag === null || ($ctx->git)($ctx->work, 'tag', '-a', $tag, '-m', $tag);
            ($ctx->git)($ctx->work, 'push', '-q', '--follow-tags', 'origin', 'main');

            return ($ctx->git)($ctx->work, 'rev-parse', 'HEAD');
        };

        ($ctx->git)($dir, 'init', '-q', '--bare', $dir . '/origin.git');
        ($ctx->git)($ctx->work, 'init', '-q');
        ($ctx->git)($ctx->work, 'remote', 'add', 'origin', $dir . '/origin.git');
        foreach (['bin', 'bootstrap', 'migrations', 'public', 'resources', 'src', 'templates'] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                $target = $ctx->work . substr($file->getPathname(), strlen($root));
                is_dir(dirname($target)) || mkdir(dirname($target), 0775, true);
                copy($file->getPathname(), $target);
            }
        }
        foreach (['.gitignore', 'composer.json', 'index.php'] as $file) {
            copy($root . '/' . $file, $ctx->work . '/' . $file);
        }
        $ctx->start = ($ctx->publish)('9.0.0', [], 'v9.0.0');
        ($ctx->git)($dir, 'clone', '-q', $dir . '/origin.git', $ctx->app);

        $ctx->head = static fn (): string => ($ctx->git)($ctx->app, 'rev-parse', 'HEAD');
        $ctx->rows = static fn (string $sql): array => (new PDO('sqlite:' . $ctx->env['DB_PATH']))->query($sql)->fetchAll(PDO::FETCH_NUM);
        $ctx->worker = static fn (string $latestTag): array => ($ctx->run)([PHP_BINARY, $root . '/tests/Support/run_installed_worker.php', $ctx->app, $latestTag]);
        $ctx->cli = static fn (string ...$command): array => ($ctx->run)([PHP_BINARY, ...$command]);

        // Only after a success: a failed test leaves its folder to look at.
        $ctx->remove = static fn (): array => ($ctx->run)(['rm', '-rf', $dir], sys_get_temp_dir());

        return $ctx;
    };
    $admin = ['user' => ['id' => 1, 'email' => 'admin@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => ['admin']]];

    $t->test('an installation is updated from the check to the restart notice, and survives a broken release', static function () use ($t, $setup, $request, $admin): void {
        $ctx = $setup();
        $web = static fn (string $path, array $post = []): array => $request($path, ['method' => $post === [] ? 'GET' : 'POST', 'post' => $post, 'session' => $admin, 'env' => $ctx->env]);
        // What an administrator does: "Check now", then confirm the commit that the dashboard shows.
        $checkAndConfirm = static function (string $tag) use ($t, $ctx, $web): string {
            $t->assertSame(302, $web('/settings/updater/check', ['x' => '1'])['status']);
            $t->assertSame([0, 'Worker finished after 1 jobs.'], [($run = ($ctx->worker)($tag))[0], substr($run[1], -29)], $run[1]);
            $page = $web('/dashboard')['body'];
            $t->assertSame(1, preg_match('/<input type="hidden" name="commit" value="([0-9a-f]{40})">/', $page, $match), 'no release on the dashboard');
            $t->assertSame(302, $web('/settings/updater/apply', ['commit' => $match[1]])['status']);

            return $match[1];
        };
        $state = static fn (): array => json_decode(($ctx->cli)('bin/updater.php', 'status')[1], true, flags: JSON_THROW_ON_ERROR);

        $t->assertSame([0, 'Migrations are up to date.'], ($ctx->cli)('bin/migrate.php'));
        (new PDO('sqlite:' . $ctx->env['DB_PATH']))->exec("INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (1, 'Kept', 'example.com', 1, '2026-01-01', '2026-01-01')");

        // A release with a migration. The branch goes on after the confirmation.
        $release = ($ctx->publish)('9.1.0', ['migrations/003_first.sql' => 'CREATE TABLE first (id INTEGER);'], 'v9.1.0');
        $t->assertSame($release, $checkAndConfirm('v9.1.0'));
        $t->assertSame($ctx->start, ($ctx->head)(), 'nothing is installed before the worker runs');
        ($ctx->publish)('not released', ['migrations/004_not_released.sql' => 'CREATE TABLE not_released (id INTEGER);']);
        $t->assertSame(0, ($run = ($ctx->worker)('v9.1.0'))[0], $run[1]);

        $now = $state();
        $t->assertSame(['success', null, true, false, 'v9.1.0', $release], [$now['last_apply_status'], $now['last_apply_error'], $now['restart_required'], $now['update_available'], $now['current_version'], $now['current_commit']]);
        $t->assertSame([$release, '9.1.0', ''], [($ctx->head)(), file_get_contents($ctx->app . '/CHANGE'), ($ctx->git)($ctx->app, 'status', '--porcelain')]);
        $t->assertSame([['first']], ($ctx->rows)("SELECT name FROM sqlite_master WHERE name IN ('first', 'not_released')"));
        $t->assertSame([['Kept']], ($ctx->rows)('SELECT name FROM projects'));
        $t->assertSame([['updater.apply.requested', 1], ['updater.apply.finished', 0]], array_map(static fn (array $row): array => [$row[0], (int) $row[1]], ($ctx->rows)("SELECT action, user_id FROM audit_logs WHERE action LIKE 'updater.apply.%' ORDER BY id")));
        $t->assertTrue(str_contains($web('/dashboard')['body'], 'Process restart is required after update.'));

        // The backup is from right before the migration.
        $backups = glob($ctx->app . '/storage/updater/backups/*.bak') ?: [];
        $t->assertSame(1, count($backups));
        $backup = new PDO('sqlite:' . $backups[0]);
        $t->assertSame([['Kept'], []], [$backup->query('SELECT name FROM projects')->fetchAll(PDO::FETCH_COLUMN), $backup->query("SELECT name FROM sqlite_master WHERE name = 'first'")->fetchAll()]);

        // A release whose second migration has a mistake: the first one is undone as well.
        ($ctx->publish)('9.2.0', ['migrations/005_broken.sql' => 'CREATE TABLE half (id INTEGER); INSERT INTO missing VALUES (1);'], 'v9.2.0');
        $checkAndConfirm('v9.2.0');
        $t->assertSame(0, ($run = ($ctx->worker)('v9.2.0'))[0], $run[1]);
        $now = $state();
        $t->assertSame(['rolled_back', true, false, 'v9.1.0', $release], [$now['last_apply_status'], $now['rollback_performed'], $now['restart_required'], $now['current_version'], $now['current_commit']], (string) $now['last_apply_error']);
        $t->assertTrue(str_starts_with((string) $now['last_apply_error'], 'migrate_failed') && str_contains((string) $now['last_apply_error'], 'missing'), (string) $now['last_apply_error']);
        $t->assertSame([$release, '9.1.0', ''], [($ctx->head)(), file_get_contents($ctx->app . '/CHANGE'), ($ctx->git)($ctx->app, 'status', '--porcelain')]);
        $t->assertSame([['first']], ($ctx->rows)("SELECT name FROM sqlite_master WHERE name IN ('first', 'not_released', 'half')"));
        $t->assertSame([['001_init.sql'], ['002_session_version.sql'], ['003_first.sql']], ($ctx->rows)('SELECT version FROM schema_migrations ORDER BY version'));
        $t->assertSame([['Kept']], ($ctx->rows)('SELECT name FROM projects'));
        $t->assertTrue(str_contains(($ctx->cli)('bin/user.php', 'list')[1], 'admin@example.com'), 'the old version works');

        // The corrected release can be installed.
        $fixed = ($ctx->publish)('9.2.1', ['migrations/005_broken.sql' => 'CREATE TABLE half (id INTEGER);'], 'v9.2.1');
        $t->assertSame($fixed, $checkAndConfirm('v9.2.1'));
        ($ctx->worker)('v9.2.1');
        $t->assertSame(['success', $fixed], [$state()['last_apply_status'], ($ctx->head)()]);
        $t->assertSame([['first'], ['half'], ['not_released']], ($ctx->rows)("SELECT name FROM sqlite_master WHERE name IN ('first', 'not_released', 'half') ORDER BY name"));
        ($ctx->remove)();
    });

    $t->test('the command line tool changes nothing without a release from GitHub', static function () use ($t, $setup): void {
        $ctx = $setup();
        ($ctx->publish)('9.1.0', [], 'v9.1.0');
        // The origin is a local folder, so no request leaves the computer.
        [$exitCode, $output] = ($ctx->cli)('bin/updater.php', 'check');
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $t->assertSame([1, 'check_error', 'origin_remote_not_supported', false], [$exitCode, $result['status'], $result['error'], $result['state']['update_available']]);

        [$exitCode, $output] = ($ctx->cli)('bin/updater.php', 'apply');
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $t->assertSame([1, 'failed', 'no_release_to_apply', null], [$exitCode, $result['status'], $result['error'], $result['backup_path']]);
        $t->assertSame($ctx->start, ($ctx->head)());
        $t->assertSame(2, ($ctx->cli)('bin/updater.php', 'unknown')[0]);
        ($ctx->remove)();
    });
};
