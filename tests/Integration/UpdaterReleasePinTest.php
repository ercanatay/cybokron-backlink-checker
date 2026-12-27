<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\DatabaseBackup;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Services\QueueService;
use BacklinkChecker\Services\SettingsService;
use BacklinkChecker\Services\UpdaterService;
use BacklinkChecker\Tests\TestRunner;

/**
 * The updater with real git repositories: an origin, and an installation that was cloned from it.
 */
return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);
    $request = require dirname(__DIR__) . '/Support/isolated_request.php';

    $git = static function (string $dir, string ...$arguments): string {
        $command = ['git', '-C', $dir, '-c', 'user.name=T', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false', '-c', 'init.defaultBranch=main', ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException(implode(' ', $arguments) . ': ' . $error);
        }

        return trim($output);
    };

    $setup = static function (array $config = []) use ($root, $git): object {
        $ctx = new stdClass();
        $dir = sys_get_temp_dir() . '/backlink_checker_pin_' . uniqid('', true);
        $ctx->origin = $dir . '/origin';
        $ctx->app = $dir . '/app';
        mkdir($ctx->origin . '/bin', 0775, true);
        $git($ctx->origin, 'init', '-q');
        file_put_contents($ctx->origin . '/.gitignore', "/data/\n/storage/\n");
        file_put_contents($ctx->origin . '/bin/migrate.php', '<?php echo "ok";');
        $ctx->commit = static function (string $version, ?string $tag = null) use ($ctx, $git): string {
            file_put_contents($ctx->origin . '/version', $version);
            $git($ctx->origin, 'add', '-A');
            $git($ctx->origin, 'commit', '-q', '-m', $version);
            if ($tag !== null) {
                $git($ctx->origin, 'tag', '-a', $tag, '-m', $tag);
            }

            return $git($ctx->origin, 'rev-parse', 'HEAD');
        };
        ($ctx->commit)('1.0.0', 'v1.0.0');
        $git($dir, 'clone', '-q', $ctx->origin, $ctx->app);

        $db = new Database($ctx->app . '/data/app.sqlite');
        $logger = new JsonLogger($ctx->app . '/storage/app.log');
        (new Migrator($db, $root . '/migrations', $logger))->migrate();
        $settings = new SettingsService($db);
        $config = new Config($config + ['DB_ABSOLUTE_PATH' => $ctx->app . '/data/app.sqlite']);
        $ctx->latest = 'v1.1.0';
        $ctx->db = $db;
        // Commands that fail without being run, as "git reset".
        $ctx->broken = [];
        $service = null;
        $service = new UpdaterService(
            $config,
            $db,
            $settings,
            new QueueService($db, $config),
            $logger,
            $ctx->app,
            // Only the address of the origin is pretended; every other command really runs.
            static function (array $command, string $cwd) use (&$service, $ctx): array {
                if (in_array($command[0] . ' ' . $command[1], $ctx->broken, true)) {
                    return ['exit_code' => 1, 'stdout' => '', 'stderr' => 'broken'];
                }

                return $command === ['git', 'remote', 'get-url', 'origin']
                    ? ['exit_code' => 0, 'stdout' => "https://github.com/ercanatay/cybokron-backlink-checker.git\n", 'stderr' => '']
                    : (new ReflectionMethod($service, 'executeCommand'))->invoke($service, $command, $cwd);
            },
            static fn (string $url): array => ['ok' => true, 'status' => 200, 'body' => ['tag_name' => $ctx->latest, 'html_url' => 'https://github.com/x'], 'error' => null]
        );
        $ctx->updater = $service;
        $ctx->head = static fn (): string => $git($ctx->app, 'rev-parse', 'HEAD');

        return $ctx;
    };

    $t->test('the release commit is installed, not the newer commits of the branch', static function () use ($t, $setup): void {
        $ctx = $setup();
        $release = ($ctx->commit)('1.1.0', 'v1.1.0');
        $tip = ($ctx->commit)('not released');

        $check = $ctx->updater->runCheck();
        $t->assertSame(['update_available', $release], [$check['status'], $check['state']['latest_commit'] ?? null], (string) $check['error']);
        $apply = $ctx->updater->runApply($release);
        $t->assertSame([true, null], [$apply['ok'], $apply['error']]);
        $t->assertSame($release, ($ctx->head)());
        $t->assertTrue($release !== $tip);
        $t->assertSame('1.1.0', file_get_contents($ctx->app . '/version'));
        $t->assertSame('v1.1.0', $apply['state']['current_version']);

        $again = $ctx->updater->runApply();
        $t->assertSame(['failed', 'no_release_to_apply'], [$again['status'], $again['error']]);
    });

    $t->test('nothing is installed when the release is not the confirmed one', static function () use ($t, $setup, $git): void {
        $ctx = $setup();
        $start = ($ctx->head)();
        $refused = static function (string $error, ?string $approved = null) use ($t, $ctx, $start): void {
            $result = $ctx->updater->runApply($approved);
            $t->assertTrue(str_starts_with((string) $result['error'], $error), $error . ' / ' . $result['error']);
            $t->assertSame(['failed', false, null, $start], [$result['status'], $result['state']['rollback_performed'], $result['backup_path'], ($ctx->head)()], $error);
        };

        $refused('no_release_to_apply');
        $first = ($ctx->commit)('1.1.0', 'v1.1.0');
        $refused('no_release_to_apply', $first);

        $ctx->updater->runCheck();
        $refused('release_changed_since_confirmation', '');
        $refused('release_changed_since_confirmation', str_repeat('0', 40));

        ($ctx->commit)('1.2.0', 'v1.2.0');
        $ctx->latest = 'v1.2.0';
        $ctx->updater->runCheck();
        $refused('release_changed_since_confirmation', $first);

        // The same tag on another commit, first only on the remote, then locally as well.
        $evil = ($ctx->commit)('changed');
        $git($ctx->origin, 'tag', '-f', 'v1.2.0', $evil);
        $refused('git_fetch_tags_failed');
        $git($ctx->app, 'tag', '-d', 'v1.2.0');
        $refused('release_tag_moved');
    });

    $t->test('unsigned releases can be refused', static function () use ($t, $setup): void {
        $ctx = $setup(['UPDATER_REQUIRE_SIGNED_TAGS' => 'true']);
        $release = ($ctx->commit)('1.1.0', 'v1.1.0');
        $ctx->updater->runCheck();
        $result = $ctx->updater->runApply($release);
        $t->assertTrue(!$result['ok'] && str_starts_with((string) $result['error'], 'git_verify_tag_failed'), (string) $result['error']);
        $t->assertTrue(($ctx->head)() !== $release);
    });

    // A release whose migration stops half-way, and a project that is added after the backup.
    $failingMigration = <<<'PHP'
        <?php
        $db = new PDO('sqlite:' . dirname(__DIR__) . '/data/app.sqlite');
        $db->exec("INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (2, 'During', 'example.com', 1, '2026-01-01', '2026-01-01')");
        if (%s) {
            $db->exec("INSERT INTO schema_migrations(version, applied_at) VALUES ('003_new.sql', '2026-01-01'); DROP TABLE saved_views; ALTER TABLE projects ADD COLUMN extra TEXT; CREATE TABLE added (id INTEGER)");
        }
        fwrite(STDERR, 'half-way');
        exit(1);
        PHP;
    $applyFailing = static function (bool $isMigrated, array $broken = [], ?callable $prepare = null) use ($setup, $failingMigration): object {
        $ctx = $setup();
        $ctx->start = ($ctx->head)();
        file_put_contents($ctx->origin . '/bin/migrate.php', sprintf($failingMigration, $isMigrated ? 'true' : 'false'));
        ($ctx->commit)('1.1.0', 'v1.1.0');
        $ctx->updater->runCheck();
        $ctx->db->pdo()->exec("INSERT INTO users(id, email, password_hash, display_name, created_at, updated_at) VALUES (1, 'a@example.com', 'x', 'A', '2026-01-01', '2026-01-01');"
            . "INSERT INTO projects(id, name, root_domain, created_by, created_at, updated_at) VALUES (1, 'Before', 'example.com', 1, '2026-01-01', '2026-01-01');"
            . "INSERT INTO project_members(project_id, user_id, role, created_at) VALUES (1, 1, 'admin', '2026-01-01')");
        $ctx->structure = static fn (): array => $ctx->db->fetchAll('SELECT type, name, sql FROM sqlite_master ORDER BY type, name');
        $ctx->before = ($ctx->structure)();
        $prepare === null || $prepare($ctx);
        $ctx->broken = $broken;
        $ctx->result = $ctx->updater->runApply();
        $ctx->broken = [];
        $ctx->projects = array_column($ctx->db->fetchAll('SELECT name FROM projects ORDER BY id'), 'name');

        return $ctx;
    };

    $t->test('a migration that stops half-way is undone for every connection', static function () use ($t, $applyFailing): void {
        $reader = null;
        $ctx = $applyFailing(true, [], static function (object $ctx) use (&$reader): void {
            // The web server reads the database during the update. A copy of the file without its -wal file would now be incomplete.
            $reader = new Database($ctx->app . '/data/app.sqlite');
            $reader->fetchAll('SELECT * FROM projects');
        });
        $t->assertSame(['rolled_back', true, $ctx->start], [$ctx->result['status'], $ctx->result['state']['rollback_performed'], ($ctx->head)()], (string) $ctx->result['error']);
        $t->assertSame($ctx->before, ($ctx->structure)());
        $t->assertSame(['Before'], $ctx->projects);
        $t->assertSame([[['name' => 'Before']], [['role' => 'admin']]], [$reader->fetchAll('SELECT name FROM projects'), $reader->fetchAll('SELECT role FROM project_members')]);
        $t->assertSame([['foreign_keys' => 1]], $ctx->db->fetchAll('PRAGMA foreign_keys'));
        $ctx->db->execute("INSERT INTO projects(name, root_domain, created_by, created_at, updated_at) VALUES ('After', 'example.com', 1, '2026-01-01', '2026-01-01')");
        $t->assertSame(2, $ctx->db->lastInsertId(), 'ids go on after the restored ones');
        $t->assertSame([['integrity_check' => 'ok']], $reader->fetchAll('PRAGMA integrity_check'));

        $backup = new PDO('sqlite:' . $ctx->result['backup_path']);
        $t->assertSame('Before', $backup->query('SELECT name FROM projects')->fetchColumn());
        $t->assertSame('0600', sprintf('%04o', fileperms($ctx->result['backup_path']) & 0777));
    });

    $t->test('without a migration the data from the time of the update stays', static function () use ($t, $applyFailing): void {
        $ctx = $applyFailing(false);
        $t->assertSame(['rolled_back', $ctx->start, ['Before', 'During']], [$ctx->result['status'], ($ctx->head)(), $ctx->projects]);
    });

    $t->test('the database is restored even if the code cannot be reset', static function () use ($t, $applyFailing): void {
        $ctx = $applyFailing(true, ['git reset']);
        $t->assertSame(['failed', false, ['Before']], [$ctx->result['status'], $ctx->result['state']['rollback_performed'], $ctx->projects]);
        $t->assertTrue(str_contains((string) $ctx->result['error'], 'half-way; rollback_error=git_reset_hard_failed: broken'), (string) $ctx->result['error']);
        $t->assertSame($ctx->before, ($ctx->structure)());
    });

    $t->test('nothing is changed without a complete backup', static function () use ($t, $applyFailing): void {
        $ctx = $applyFailing(true, [], static function (object $ctx): void {
            mkdir($ctx->app . '/storage/updater/backups', 0500, true);
        });
        $t->assertTrue(str_starts_with((string) $ctx->result['error'], 'database_backup_failed'), (string) $ctx->result['error']);
        $t->assertSame(['failed', false, null, $ctx->start, ['Before']], [$ctx->result['status'], $ctx->result['state']['rollback_performed'], $ctx->result['backup_path'], ($ctx->head)(), $ctx->projects]);

        // Local changes survive an error that comes before the update has begun.
        $ctx = $applyFailing(true, ['git status'], static fn (object $ctx) => file_put_contents($ctx->app . '/version', 'local change'));
        $t->assertSame(['failed', false, 'local change'], [$ctx->result['status'], $ctx->result['state']['rollback_performed'], file_get_contents($ctx->app . '/version')]);
    });

    $t->test('a damaged backup is never restored', static function () use ($t, $setup): void {
        $ctx = $setup();
        $ctx->db->execute("INSERT INTO settings(key, value_json, updated_at) VALUES ('kept', '1', '2026-01-01')");
        $backup = DatabaseBackup::create($ctx->db, $ctx->app . '/storage/b');
        $other = DatabaseBackup::create($ctx->db, $ctx->app . '/storage/b');
        $t->assertTrue($backup->path !== $other->path, 'two backups in one second');
        $t->assertSame(false, $backup->isOutdated());
        $ctx->db->execute('CREATE TABLE later (id INTEGER)');
        $t->assertSame(true, $backup->isOutdated());

        file_put_contents($backup->path, 'x', FILE_APPEND);
        unlink($other->path);
        foreach ([$backup, $other] as $unusable) {
            try {
                $unusable->restore();
                $t->assertTrue(false, 'restored');
            } catch (RuntimeException $e) {
                $t->assertTrue(str_starts_with($e->getMessage(), 'database_restore_failed'), $e->getMessage());
            }
            $t->assertSame([1, 0], [count($ctx->db->fetchAll("SELECT 1 FROM settings WHERE key = 'kept'")), count($ctx->db->fetchAll('SELECT 1 FROM later'))]);
        }
    });

    $t->test('a restore that fails changes nothing', static function () use ($t, $setup): void {
        $ctx = $setup();
        $backup = DatabaseBackup::create($ctx->db, $ctx->app . '/storage/b');
        $ctx->db->execute('CREATE TABLE later (id INTEGER)');
        $writer = new PDO('sqlite:' . $ctx->app . '/data/app.sqlite');
        $writer->exec('BEGIN IMMEDIATE');
        $ctx->db->pdo()->setAttribute(PDO::ATTR_TIMEOUT, 0);
        try {
            $backup->restore();
            $t->assertTrue(false, 'restored');
        } catch (RuntimeException $e) {
            $t->assertTrue(str_contains($e->getMessage(), 'locked'), $e->getMessage());
        }
        $writer->exec('COMMIT');
        $t->assertSame([], $ctx->db->fetchAll('SELECT * FROM later'));
        $t->assertSame([['foreign_keys' => 1]], $ctx->db->fetchAll('PRAGMA foreign_keys'));
        $backup->restore();
        $t->assertSame(false, $backup->isOutdated(), 'the next try works');
    });

    $t->test('commands with much output do not block the updater', static function () use ($t, $setup): void {
        $ctx = $setup();
        $run = new ReflectionMethod($ctx->updater, 'executeCommand');
        $result = $run->invoke($ctx->updater, [PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("e", 300000)); echo str_repeat("o", 300000); exit(3);'], $ctx->app);
        $t->assertSame([3, 300000, 300000], [$result['exit_code'], strlen($result['stdout']), strlen($result['stderr'])]);
    });

    $t->test('the dashboard sends the commit that it shows', static function () use ($t, $request): void {
        $commit = str_repeat('b', 40);
        $session = ['user' => ['id' => 1, 'email' => 'a@example.com', 'display_name' => 'A', 'locale' => 'en-US', 'roles' => ['admin']]];
        $sql = ["INSERT INTO settings(key, value_json, updated_at) VALUES ('updater.state', '" . json_encode(['latest_version' => 'v9.0.0', 'latest_commit' => $commit, 'update_available' => true, 'current_version' => 'v1.0.0', 'current_commit' => str_repeat('a', 40), 'current_branch' => 'main']) . "', '2026-01-01')"];
        $page = $request('/dashboard', ['session' => $session, 'sql' => $sql])['body'];
        $t->assertTrue(str_contains($page, '9.0.0<br><span class="muted">bbbbbbbbbbbb</span>'));
        $t->assertTrue(str_contains($page, '<input type="hidden" name="commit" value="' . $commit . '">'));

        $post = $request('/settings/updater/apply', ['method' => 'POST', 'session' => $session, 'post' => ['commit' => $commit], 'query' => "SELECT payload_json FROM jobs WHERE type = 'updater.apply'"]);
        $t->assertSame(['trigger' => 'web', 'commit' => $commit], json_decode($post['rows'][0]['payload_json'], true));
    });
};
