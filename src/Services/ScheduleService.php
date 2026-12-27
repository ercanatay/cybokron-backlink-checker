<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Database\Database;
use BacklinkChecker\Domain\Url\UrlNormalizer;
use BacklinkChecker\Exceptions\ValidationException;
use BacklinkChecker\Logging\JsonLogger;

final class ScheduleService
{
    private const MAX_INTERVAL_HOURS = 8760;

    /** A schedule that fails this often in a row is paused. */
    private const MAX_FAILURES = 5;

    private const DAYS = ['SU' => 0, 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6];

    public function __construct(
        private readonly Database $db,
        private readonly UrlNormalizer $normalizer = new UrlNormalizer()
    ) {
    }

    /**
     * @param array<int, string> $targets
     */
    public function create(
        int $projectId,
        int $createdBy,
        string $name,
        string $rootDomain,
        array $targets,
        string $rrule,
        string $timezone
    ): int {
        $rrule = strtoupper(trim($rrule));
        if (!$this->isSupportedRrule($rrule)) {
            throw new ValidationException('Unsupported RRULE. Use hourly or weekly rule format', ['message_key' => 'validation.rrule']);
        }

        $timezone = trim($timezone);
        try {
            $now = new \DateTimeImmutable('now', new \DateTimeZone($timezone));
        } catch (\Throwable) {
            throw new ValidationException('Invalid time zone', ['message_key' => 'validation.timezone']);
        }

        // The same rules as for a scan: otherwise every run of the schedule would fail later.
        $rootDomain = ScanInput::rootDomain($this->normalizer, $rootDomain);
        $targets = ScanInput::urls($this->normalizer, $targets);
        $nextRun = $this->nextRunAt($rrule, $now);

        $this->db->execute(
            'INSERT INTO schedules(project_id, name, root_domain, targets_json, rrule, timezone, next_run_at, created_by, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $projectId,
                trim($name),
                $rootDomain,
                json_encode($targets),
                $rrule,
                $timezone,
                $nextRun->setTimezone(new \DateTimeZone('UTC'))->format('c'),
                $createdBy,
                gmdate('c'),
                gmdate('c'),
            ]
        );

        return $this->db->lastInsertId();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function dueSchedules(): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM schedules WHERE is_active = 1 AND next_run_at <= ? ORDER BY next_run_at ASC',
            [gmdate('c')]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listByProject(int $projectId): array
    {
        return $this->db->fetchAll('SELECT * FROM schedules WHERE project_id = ? ORDER BY created_at DESC', [$projectId]);
    }

    /**
     * Starts a scan for every due schedule. Each schedule is handled on its own, so a broken one never holds up the others.
     *
     * @return array{processed: int, failed: int}
     */
    public function runDue(ScanService $scans, JsonLogger $logger): array
    {
        $summary = ['processed' => 0, 'failed' => 0];
        foreach ($this->dueSchedules() as $schedule) {
            $scheduleId = (int) $schedule['id'];
            try {
                $this->planNextRun($schedule);
                $targets = json_decode((string) $schedule['targets_json'], true);
                $scanId = $scans->createScan(
                    (int) $schedule['project_id'],
                    (int) $schedule['created_by'],
                    (string) $schedule['root_domain'],
                    array_map(strval(...), array_filter(is_array($targets) ? $targets : [], is_scalar(...))),
                    'moz'
                );
                $this->recordRun($scheduleId, $scanId, 'scheduled');
                $summary['processed']++;
            } catch (\Throwable $e) {
                $summary['failed']++;
                $logger->error('schedule.run.failed', ['schedule_id' => $scheduleId, 'project_id' => (int) $schedule['project_id'], 'error' => $e->getMessage()]);
                $this->handleFailure($scheduleId, $e, $logger);
            }
        }

        return $summary;
    }

    public function setActive(int $scheduleId, bool $active): bool
    {
        $schedule = $this->db->fetchOne('SELECT * FROM schedules WHERE id = ?', [$scheduleId]);
        if ($schedule === null) {
            return false;
        }

        if ($active) {
            $this->planNextRun($schedule);
        }

        return $this->db->execute('UPDATE schedules SET is_active = ?, updated_at = ? WHERE id = ?', [$active ? 1 : 0, gmdate('c'), $scheduleId]);
    }

    public function delete(int $scheduleId): bool
    {
        if ($this->db->fetchOne('SELECT id FROM schedules WHERE id = ?', [$scheduleId]) === null) {
            return false;
        }

        return $this->db->execute('DELETE FROM schedules WHERE id = ?', [$scheduleId]);
    }

    /**
     * Comes before the scan is created: whatever happens next, the schedule is no longer due.
     *
     * @param array<string, mixed> $schedule
     */
    private function planNextRun(array $schedule): void
    {
        try {
            $next = $this->nextRunAt((string) $schedule['rrule'], new \DateTimeImmutable('now', new \DateTimeZone((string) $schedule['timezone'])));
        } catch (\Throwable $e) {
            // Only rows from older versions can have an unusable time zone. There is no next run to plan.
            $this->db->execute('UPDATE schedules SET is_active = 0, updated_at = ? WHERE id = ?', [gmdate('c'), $schedule['id']]);
            throw $e;
        }

        $this->db->execute(
            'UPDATE schedules SET last_run_at = ?, next_run_at = ?, updated_at = ? WHERE id = ?',
            [gmdate('c'), $next->setTimezone(new \DateTimeZone('UTC'))->format('c'), gmdate('c'), $schedule['id']]
        );
    }

    private function recordRun(int $scheduleId, ?int $scanId, string $status, ?string $errorMessage = null): void
    {
        $this->db->execute(
            'INSERT INTO schedule_runs(schedule_id, scan_id, status, error_message, created_at, completed_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$scheduleId, $scanId, $status, $errorMessage, gmdate('c'), gmdate('c')]
        );
    }

    private function handleFailure(int $scheduleId, \Throwable $error, JsonLogger $logger): void
    {
        try {
            // A busy project is no fault of the schedule, so it does not count towards the pause.
            $isBusy = $error instanceof ValidationException && ($error->details()['message_key'] ?? null) === ScanService::ACTIVE_LIMIT;
            $this->recordRun($scheduleId, null, $isBusy ? 'skipped' : 'failed', $error->getMessage());

            $lastRuns = array_column(
                $this->db->fetchAll('SELECT status FROM schedule_runs WHERE schedule_id = ? ORDER BY id DESC LIMIT ' . self::MAX_FAILURES, [$scheduleId]),
                'status'
            );
            if ($lastRuns === array_fill(0, self::MAX_FAILURES, 'failed')) {
                $this->setActive($scheduleId, false);
                $logger->warning('schedule.paused', ['schedule_id' => $scheduleId, 'failures' => self::MAX_FAILURES]);
            }
        } catch (\Throwable $e) {
            $logger->error('schedule.failure_not_recorded', ['schedule_id' => $scheduleId, 'error' => $e->getMessage()]);
        }
    }

    private function isSupportedRrule(string $rrule): bool
    {
        $parts = $this->rruleParts($rrule);
        $isNumber = static fn (string $key, int $min, int $max): bool => !isset($parts[$key])
            || (preg_match('/^\d{1,4}$/D', $parts[$key]) === 1 && (int) $parts[$key] >= $min && (int) $parts[$key] <= $max);

        return match ($parts['FREQ'] ?? '') {
            'HOURLY' => $isNumber('INTERVAL', 1, self::MAX_INTERVAL_HOURS),
            'WEEKLY' => isset($parts['BYDAY']) && array_diff(explode(',', $parts['BYDAY']), array_keys(self::DAYS)) === []
                && $isNumber('BYHOUR', 0, 23) && $isNumber('BYMINUTE', 0, 59),
            default => false,
        };
    }

    /**
     * @return array<string, string>
     */
    private function rruleParts(string $rrule): array
    {
        $parts = [];
        foreach (explode(';', $rrule) as $part) {
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            if (trim($k) !== '') {
                $parts[strtoupper(trim($k))] = strtoupper(trim($v));
            }
        }

        return $parts;
    }

    private function nextRunAt(string $rrule, \DateTimeImmutable $from): \DateTimeImmutable
    {
        $parts = $this->rruleParts($rrule);

        if (($parts['FREQ'] ?? '') === 'HOURLY') {
            $interval = min(self::MAX_INTERVAL_HOURS, max(1, (int) ($parts['INTERVAL'] ?? 1)));
            return $from->modify('+' . $interval . ' hour');
        }

        $days = explode(',', (string) ($parts['BYDAY'] ?? 'MO'));
        $byHour = (int) ($parts['BYHOUR'] ?? 9);
        $byMinute = (int) ($parts['BYMINUTE'] ?? 0);

        $candidate = $from->setTime($byHour, $byMinute);
        for ($i = 0; $i < 14; $i++) {
            $code = array_search((int) $candidate->format('w'), self::DAYS, true);
            if ($code !== false && in_array($code, $days, true) && $candidate > $from) {
                return $candidate;
            }
            $candidate = $candidate->modify('+1 day')->setTime($byHour, $byMinute);
        }

        return $from->modify('+7 day')->setTime($byHour, $byMinute);
    }
}
