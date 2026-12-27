<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Exceptions\ValidationException;
use BacklinkChecker\Support\PrivateFiles;

final class ExportService
{
    /** The same export of an unchanged scan is not written again for this long. */
    private const REUSE_SECONDS = 3600;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config
    ) {
    }

    public function requestExport(int $scanId, int $projectId, int $requestedBy, string $format): int
    {
        $format = strtolower($format);
        if (!in_array($format, ['csv', 'txt', 'xlsx', 'json'], true)) {
            throw new ValidationException('Invalid export format');
        }

        // An export is a plain link. Without this, every click or prefetch would leave another file on the disk.
        $existing = $this->db->fetchOne(
            'SELECT e.id, e.file_path FROM exports e JOIN scans s ON s.id = e.scan_id '
            . "WHERE e.scan_id = ? AND e.project_id = ? AND e.format = ? AND e.status = 'ready' AND e.created_at > s.updated_at AND e.created_at > ? "
            . 'ORDER BY e.id DESC LIMIT 1',
            [$scanId, $projectId, $format, gmdate('c', time() - self::REUSE_SECONDS)]
        );
        if ($existing !== null && is_file((string) $existing['file_path'])) {
            return (int) $existing['id'];
        }

        $this->db->execute(
            'INSERT INTO exports(scan_id, project_id, format, status, requested_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$scanId, $projectId, $format, 'queued', $requestedBy, gmdate('c')]
        );
        $exportId = $this->db->lastInsertId();

        $this->buildExport($exportId);

        return $exportId;
    }

    public function buildExport(int $exportId): void
    {
        $export = $this->db->fetchOne('SELECT * FROM exports WHERE id = ?', [$exportId]);
        if ($export === null) {
            return;
        }

        $rows = $this->db->fetchAll(
            'SELECT r.*, t.url AS target_url FROM scan_results r JOIN scan_targets t ON t.id = r.target_id WHERE r.scan_id = ? ORDER BY r.id ASC',
            [$export['scan_id']]
        );

        $dir = $this->config->string('EXPORT_ABSOLUTE_PATH');
        PrivateFiles::directory($dir);

        $filename = 'scan_' . $export['scan_id'] . '_export_' . $exportId . '.' . $export['format'];
        $path = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;

        $written = PrivateFiles::create(fn (): bool => match ($export['format']) {
            'csv' => $this->writeCsv($path, $rows, ','),
            'txt' => $this->writeCsv($path, $rows, "\t"),
            'json' => file_put_contents($path, json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false,
            'xlsx' => $this->writeXlsx($path, $rows),
            default => false,
        });

        if ($written && is_file($path)) {
            $this->db->execute(
                'UPDATE exports SET status = ?, file_path = ?, completed_at = ? WHERE id = ?',
                ['ready', $path, gmdate('c'), $exportId]
            );
        } else {
            $this->db->execute(
                'UPDATE exports SET status = ?, completed_at = ? WHERE id = ?',
                ['failed', gmdate('c'), $exportId]
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function writeCsv(string $path, array $rows, string $delimiter): bool
    {
        $fh = fopen($path, 'wb');
        if ($fh === false) {
            return false;
        }

        $headers = ['Source URL', 'Source Domain', 'Final URL', 'HTTP Status', 'Meta Noindex', 'X-Robots Noindex', 'Backlink', 'Link Type', 'Anchor Text', 'DA', 'PA', 'Error'];
        // An empty escape character gives RFC 4180 output; PHP's legacy "\\" default breaks fields containing \".
        fputcsv($fh, $headers, $delimiter, '"', '');

        foreach ($rows as $row) {
            fputcsv($fh, [
                $this->plainText($row['source_url'] ?? ''),
                $this->plainText($row['source_domain'] ?? ''),
                $this->plainText($row['final_url'] ?? ''),
                $row['http_status'] ?? '',
                (int) ($row['robots_noindex'] ?? 0) === 1 ? 'Yes' : 'No',
                (int) ($row['x_robots_noindex'] ?? 0) === 1 ? 'Yes' : 'No',
                (int) ($row['backlink_found'] ?? 0) === 1 ? 'Yes' : 'No',
                $row['best_link_type'] ?? 'none',
                $this->plainText($row['anchor_text'] ?? ''),
                $row['domain_authority'] ?? '',
                $row['page_authority'] ?? '',
                $this->plainText($row['error_message'] ?? ''),
            ], $delimiter, '"', '');
        }

        fclose($fh);
        return true;
    }

    /**
     * Spreadsheets run a CSV cell that starts like a formula. The apostrophe makes it text; the scanned site chose the
     * content. XLSX needs no such mark, because its cells have a type.
     */
    private function plainText(mixed $value): string
    {
        $text = (string) $value;

        return preg_match('/^(?:[\t\r\n]|[\s\x{00A0}\x{200B}\x{FEFF}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}])/u', $text) !== 0 ? "'" . $text : $text;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function writeXlsx(string $path, array $rows): bool
    {
        $headers = ['Source URL', 'Source Domain', 'Final URL', 'HTTP Status', 'Meta Noindex', 'X-Robots Noindex', 'Backlink', 'Link Type', 'Anchor Text', 'DA', 'PA', 'Error'];

        $sheetRows = [];
        $sheetRows[] = $headers;
        foreach ($rows as $row) {
            $sheetRows[] = [
                (string) ($row['source_url'] ?? ''),
                (string) ($row['source_domain'] ?? ''),
                (string) ($row['final_url'] ?? ''),
                (string) ($row['http_status'] ?? ''),
                ((int) ($row['robots_noindex'] ?? 0) === 1) ? 'Yes' : 'No',
                ((int) ($row['x_robots_noindex'] ?? 0) === 1) ? 'Yes' : 'No',
                ((int) ($row['backlink_found'] ?? 0) === 1) ? 'Yes' : 'No',
                (string) ($row['best_link_type'] ?? 'none'),
                (string) ($row['anchor_text'] ?? ''),
                (string) ($row['domain_authority'] ?? ''),
                (string) ($row['page_authority'] ?? ''),
                (string) ($row['error_message'] ?? ''),
            ];
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return false;
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $zip->addFromString('_rels/.rels', $this->relsXml());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->sheetXml($sheetRows));
        $zip->close();
        return true;
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>';
    }

    private function relsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Results" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '</Relationships>';
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function sheetXml(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        foreach ($rows as $rIdx => $row) {
            $rowNum = $rIdx + 1;
            $xml .= '<row r="' . $rowNum . '">';
            foreach ($row as $cIdx => $cell) {
                $cellRef = $this->columnName($cIdx) . $rowNum;
                $escaped = htmlspecialchars($cell, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= '<c r="' . $cellRef . '" t="inlineStr"><is><t>' . $escaped . '</t></is></c>';
            }
            $xml .= '</row>';
        }

        $xml .= '</sheetData></worksheet>';
        return $xml;
    }

    private function columnName(int $index): string
    {
        $name = '';
        $n = $index + 1;
        while ($n > 0) {
            $n--;
            $name = chr($n % 26 + 65) . $name;
            $n = intdiv($n, 26);
        }

        return $name;
    }

    /**
     * @return int Number of deleted exports
     */
    public function deleteOlderThan(string $threshold): int
    {
        $deleted = 0;
        foreach ($this->db->fetchAll('SELECT id, file_path FROM exports WHERE created_at < ?', [$threshold]) as $export) {
            $path = (string) $export['file_path'];
            // A file that cannot be deleted keeps its row, so the next run tries again.
            if ($path !== '' && is_file($path) && $this->isValidExportPath($path) && !unlink($path)) {
                continue;
            }
            $this->db->execute('DELETE FROM exports WHERE id = ?', [$export['id']]);
            $deleted++;
        }

        return $deleted;
    }

    public function isValidExportPath(string $path): bool
    {
        $allowedDir = realpath($this->config->string('EXPORT_ABSOLUTE_PATH'));
        $targetPath = realpath($path);

        if ($allowedDir === false || $targetPath === false) {
            return false;
        }

        return str_starts_with($targetPath, $allowedDir . DIRECTORY_SEPARATOR);
    }
}
