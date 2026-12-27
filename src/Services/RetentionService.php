<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;

/**
 * Deletes old operational data. Projects, scans and their results stay until they are deleted on purpose.
 */
final class RetentionService
{
    private const SETTING = 'retention.days';

    private const MAX_BACKUPS = 5;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly SettingsService $settings,
        private readonly ExportService $exports
    ) {
    }

    /**
     * The value saved on the dashboard; RETENTION_DAYS only counts until an administrator saves one.
     */
    public function days(): int
    {
        $saved = $this->settings->get(self::SETTING)['days'] ?? null;

        return max(1, is_numeric($saved) ? (int) $saved : $this->config->int('RETENTION_DAYS', 90));
    }

    public function setDays(int $days): void
    {
        $this->settings->set(self::SETTING, ['days' => $days]);
    }

    /**
     * @return array{retention_days: int, threshold: string, deleted: array<string, int>}
     */
    public function cleanup(): array
    {
        $days = $this->days();
        $threshold = gmdate('c', time() - ($days * 86400));

        $tables = [
            'telemetry_events' => 'created_at < ?',
            'audit_logs' => 'created_at < ?',
            'webhook_deliveries' => 'created_at < ?',
            'schedule_runs' => 'created_at < ?',
            // A job that still waits is work, not history.
            'jobs' => "created_at < ? AND status NOT IN ('queued', 'running')",
        ];

        $deleted = [];
        foreach ($tables as $table => $condition) {
            $deleted[$table] = $this->delete($table, $condition, $threshold);
        }

        // These have their own, shorter lifetime.
        $deleted['rate_limits'] = $this->delete('rate_limits', 'window_started_at < ?', gmdate('c', time() - 86400));
        $deleted['provider_cache'] = $this->delete('provider_cache', 'expires_at < ?', gmdate('c'));

        $deleted['exports'] = $this->exports->deleteOlderThan($threshold);
        $deleted['backups'] = $this->deleteBackups($days);

        return ['retention_days' => $days, 'threshold' => $threshold, 'deleted' => $deleted];
    }

    private function delete(string $table, string $condition, string $value): int
    {
        $count = (int) ($this->db->fetchOne('SELECT COUNT(*) AS c FROM ' . $table . ' WHERE ' . $condition, [$value])['c'] ?? 0);
        $this->db->execute('DELETE FROM ' . $table . ' WHERE ' . $condition, [$value]);

        return $count;
    }

    /**
     * The newest backup always stays, whatever its age.
     */
    private function deleteBackups(int $days): int
    {
        $files = [];
        foreach (glob($this->config->string('ROOT_PATH') . '/' . UpdaterService::BACKUP_DIRECTORY . '/*.bak') ?: [] as $file) {
            $files[$file] = (int) filemtime($file);
        }
        arsort($files);

        $deleted = 0;
        foreach (array_keys($files) as $index => $file) {
            $isOld = $files[$file] < time() - $days * 86400;
            if ($index > 0 && ($isOld || $index >= self::MAX_BACKUPS) && unlink($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
