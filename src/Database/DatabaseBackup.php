<?php

declare(strict_types=1);

namespace BacklinkChecker\Database;

use BacklinkChecker\Support\PrivateFiles;
use PDO;

/**
 * One checked copy of the database, and the way back to it while other processes keep the database open.
 * Copying the file itself is not safe: changes may still be in the -wal file, or arrive during the copy.
 */
final class DatabaseBackup
{
    private function __construct(
        private readonly Database $db,
        public readonly string $path,
        private readonly string $hash,
        private readonly string $structure
    ) {
    }

    /**
     * @throws \RuntimeException if there is no complete copy
     */
    public static function create(Database $db, string $directory): self
    {
        PrivateFiles::directory($directory);
        $path = sprintf('%s/app.sqlite.%s_%s.bak', $directory, gmdate('Ymd_His'), bin2hex(random_bytes(4)));
        $structure = self::structure($db->pdo());

        try {
            PrivateFiles::create(static fn (): bool => $db->execute('VACUUM INTO ?', [$path]));
            self::check($path);
            $hash = (string) hash_file('sha256', $path);
        } catch (\Throwable $e) {
            @unlink($path);
            throw new \RuntimeException('database_backup_failed: ' . $e->getMessage(), 0, $e);
        }

        return new self($db, $path, $hash, $structure);
    }

    /**
     * Whether a migration has changed the database since the backup.
     */
    public function isOutdated(): bool
    {
        return self::structure($this->db->pdo()) !== $this->structure;
    }

    /**
     * Replaces all content in one transaction: other processes see either the old or the restored database, and an error changes nothing.
     *
     * @throws \RuntimeException
     */
    public function restore(): void
    {
        if (!is_file($this->path) || !hash_equals($this->hash, (string) hash_file('sha256', $this->path))) {
            throw new \RuntimeException('database_restore_failed: the backup is missing or has changed');
        }

        $pdo = $this->db->pdo();
        try {
            self::check($this->path);
            // Neither works inside of a transaction. With foreign keys on, dropping a table would delete rows elsewhere.
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $this->db->execute('ATTACH DATABASE ? AS backup', [$this->path]);
            $pdo->exec('BEGIN IMMEDIATE');
            $this->replaceContent($pdo);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\PDOException) {
                // There was no transaction yet.
            }
            throw new \RuntimeException('database_restore_failed: ' . $e->getMessage(), 0, $e);
        } finally {
            try {
                $pdo->exec('DETACH DATABASE backup');
            } catch (\PDOException) {
                // It was not attached.
            }
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    private function replaceContent(PDO $pdo): void
    {
        $objects = static fn (string $schema, string $types): array => $pdo->query(
            "SELECT type, name, sql FROM {$schema}.sqlite_master WHERE type IN ({$types}) AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY rowid"
        )->fetchAll();
        $quote = static fn (string $name): string => '"' . str_replace('"', '""', $name) . '"';

        // Indexes and triggers disappear together with their table.
        foreach ($objects('main', "'view', 'table'") as $object) {
            $pdo->exec('DROP ' . $object['type'] . ' main.' . $quote($object['name']));
        }
        foreach ($objects('backup', "'table'") as $table) {
            $name = $quote($table['name']);
            $pdo->exec((string) $table['sql']);
            $pdo->exec("INSERT INTO main.{$name} SELECT * FROM backup.{$name}");
        }
        if ($pdo->query("SELECT 1 FROM backup.sqlite_master WHERE name = 'sqlite_sequence'")->fetchColumn() !== false) {
            $pdo->exec('DELETE FROM main.sqlite_sequence');
            $pdo->exec('INSERT INTO main.sqlite_sequence SELECT * FROM backup.sqlite_sequence');
        }
        foreach ($objects('backup', "'index', 'view', 'trigger'") as $object) {
            // Indexes that belong to a UNIQUE or PRIMARY KEY rule have no statement of their own.
            if ($object['sql'] !== null) {
                $pdo->exec((string) $object['sql']);
            }
        }

        if (self::structure($pdo) !== $this->structure) {
            throw new \RuntimeException('the restored structure differs');
        }
        if ($pdo->query('PRAGMA main.integrity_check')->fetchColumn() !== 'ok') {
            throw new \RuntimeException('the restored data is damaged');
        }
    }

    private static function check(string $path): void
    {
        $copy = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        if ($copy->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            throw new \RuntimeException('the backup is damaged');
        }
    }

    /**
     * Tables, indexes and applied migrations; a migration can also change nothing but data.
     */
    private static function structure(PDO $pdo): string
    {
        $objects = $pdo->query('SELECT type, name, tbl_name, sql FROM main.sqlite_master ORDER BY type, name')->fetchAll(PDO::FETCH_NUM);
        $hasMigrations = in_array('schema_migrations', array_column($objects, 1), true);
        $versions = $hasMigrations ? $pdo->query('SELECT version FROM main.schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN) : [];

        return hash('sha256', (string) json_encode([$objects, $versions], JSON_THROW_ON_ERROR));
    }
}
