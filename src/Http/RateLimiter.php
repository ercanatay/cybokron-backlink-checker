<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

use BacklinkChecker\Database\Database;

final class RateLimiter
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Counts one request and tells whether it is within the limit.
     *
     * @param (callable(): void)|null $onExceeded Called once per window, for the first request over the limit
     */
    public function hit(string $key, int $limit, int $windowSeconds, ?callable $onExceeded = null): bool
    {
        $now = time();
        $window = gmdate('c', $now - ($now % $windowSeconds));

        // The transaction begins with the write, so requests at the same time are counted one after the other.
        $hits = $this->db->transaction(function () use ($key, $window): int {
            $this->db->execute(
                'INSERT INTO rate_limits(key, window_started_at, hit_count) VALUES (?, ?, 1) ON CONFLICT(key) DO UPDATE SET '
                . 'hit_count = CASE WHEN window_started_at = excluded.window_started_at THEN hit_count + 1 ELSE 1 END, window_started_at = excluded.window_started_at',
                [$key, $window]
            );

            return (int) ($this->db->fetchOne('SELECT hit_count FROM rate_limits WHERE key = ?', [$key])['hit_count'] ?? 0);
        });

        // A limit below 1 always let the first request of a window through.
        $limit = max(1, $limit);
        if ($hits === $limit + 1 && $onExceeded !== null) {
            $onExceeded();
        }

        return $hits <= $limit;
    }

    /**
     * Removes one counted request, for example a login that turned out to be right.
     */
    public function takeBack(string $key): void
    {
        $this->db->execute('UPDATE rate_limits SET hit_count = hit_count - 1 WHERE key = ? AND hit_count > 0', [$key]);
    }
}
