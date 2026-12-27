<?php

declare(strict_types=1);

namespace BacklinkChecker\Support;

/**
 * Database, logs, exports and backups contain project data, so other accounts on the same machine get no access to them.
 */
final class PrivateFiles
{
    /**
     * Runs $write; files and folders that it creates get the modes 0600 and 0700.
     * The mask is not set for the whole process: the updater's git would then hide new code files from the web server.
     *
     * @template T
     * @param callable():T $write
     * @return T
     */
    public static function create(callable $write): mixed
    {
        $previous = umask(0077);
        try {
            return $write();
        } finally {
            umask($previous);
        }
    }

    public static function directory(string $path): void
    {
        if (!is_dir($path)) {
            self::create(static fn (): bool => mkdir($path, 0700, true));
        }
    }

    /**
     * Closes a file or folder from an older version. A group that may write keeps its access,
     * because then the web server and the worker may be different accounts of that group.
     */
    public static function restrict(string $path): void
    {
        $mode = @fileperms($path);
        if ($mode === false) {
            return;
        }

        $mode &= 0777;
        $allowed = ($mode & 0020) !== 0 ? 0770 : 0700;
        if (($mode & ~$allowed) !== 0) {
            // Only the owner can do this; the other account of a shared group has nothing to change.
            @chmod($path, $mode & $allowed);
        }
    }
}
