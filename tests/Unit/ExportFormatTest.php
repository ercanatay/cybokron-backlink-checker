<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Services\ExportService;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $t->test('exports emit no PHP diagnostics and CSV is RFC 4180 compliant', static function () use ($t): void {
        $dir = sys_get_temp_dir() . '/backlink_checker_export_' . uniqid('', true);
        $db = new Database($dir . '/app.sqlite');
        (new Migrator($db, dirname(__DIR__, 2) . '/migrations', new JsonLogger($dir . '/app.log')))->migrate();

        $anchor = 'say \\"hi\\", ' . "ğüş\nline2 C:\\";
        $now = gmdate('c');
        $db->execute('INSERT INTO users(email, password_hash, display_name, locale, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', ['a@example.com', 'x', 'A', 'en-US', $now, $now]);
        $db->execute('INSERT INTO projects(name, description, root_domain, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', ['P', '', 'example.com', 1, $now, $now]);
        $db->execute('INSERT INTO scans(project_id, requested_by, status, provider, root_domain, total_targets, correlation_id, created_at, updated_at) VALUES (1, 1, ?, ?, ?, 1, ?, ?, ?)', ['completed', 'moz', 'example.com', 'c', $now, $now]);
        $db->execute('INSERT INTO scan_targets(scan_id, url, normalized_url, status, created_at, updated_at) VALUES (1, ?, ?, ?, ?, ?)', ['https://a.test/', 'https://a.test/', 'completed', $now, $now]);
        $db->execute(
            'INSERT INTO scan_results(scan_id, target_id, source_url, source_domain, final_url, final_domain, http_status, fetch_status, redirect_chain, robots_noindex, x_robots_noindex, backlink_found, best_link_type, anchor_text, provider_status, fetched_at, created_at) '
            . "VALUES (1, 1, 'https://a.test/', 'a.test', 'https://a.test/', 'a.test', 200, 'ok', '[]', 1, 0, 1, 'ugc', ?, 'ok', ?, ?)",
            [$anchor, $now, $now]
        );

        $exports = new ExportService($db, new Config(['EXPORT_ABSOLUTE_PATH' => $dir]));

        // Handlers see every diagnostic, whatever error_reporting is set to.
        $diagnostics = [];
        set_error_handler(static function (int $no, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;
            return true;
        });
        try {
            foreach (['csv' => ',', 'txt' => "\t", 'json' => null, 'xlsx' => null] as $format => $delimiter) {
                $export = $db->fetchOne('SELECT * FROM exports WHERE id = ?', [$exports->requestExport(1, 1, 1, $format)]);
                $t->assertSame('ready', $export['status'], $format);

                if ($delimiter !== null) {
                    $fh = fopen($export['file_path'], 'rb');
                    fgetcsv($fh, null, $delimiter, '"', '');
                    $row = fgetcsv($fh, null, $delimiter, '"', '');
                    fclose($fh);
                    $t->assertSame(12, count($row), $format . ' column count');
                    $t->assertSame($anchor, $row[8], $format . ' anchor round trip');
                    $t->assertSame(['Yes', 'No', 'Yes', 'ugc'], array_slice($row, 4, 4));
                }
            }
        } finally {
            restore_error_handler();
            $db = $exports = null;
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }

        $t->assertSame([], array_values(array_unique($diagnostics)));
    });

    $t->test('cells that look like a formula stay text in CSV and TXT', static function () use ($t): void {
        $service = new ExportService((new ReflectionClass(Database::class))->newInstanceWithoutConstructor(), new Config([]));
        $write = static function (string $method, array $rows, mixed ...$more) use ($service): string {
            $path = (string) tempnam(sys_get_temp_dir(), 'blc');
            (new ReflectionMethod($service, $method))->invoke($service, $path, $rows, ...$more);

            return $path;
        };
        $formulas = ['=HYPERLINK("https://evil.example","x")', '+1', '-1+1', '@SUM(1)', " \t=1", "\tx", "\r=1", "\u{00A0}=1", "\u{FEFF}=1", "\u{FF1D}1", "\xFF=1"];
        $harmless = ['', 'plain', 'a=b', "'=1", 'ğüş - x', '1-2', '"=1"'];
        $rows = array_map(static fn (string $text): array => ['source_url' => $text, 'source_domain' => $text, 'final_url' => $text, 'anchor_text' => $text, 'error_message' => $text, 'domain_authority' => -1.5], [...$formulas, ...$harmless]);

        foreach ([',', "\t"] as $delimiter) {
            $path = $write('writeCsv', $rows, $delimiter);
            $file = fopen($path, 'rb');
            fgetcsv($file, null, $delimiter, '"', '');
            foreach ($rows as $index => $row) {
                $cells = fgetcsv($file, null, $delimiter, '"', '');
                $expected = ($index < count($formulas) ? "'" : '') . $row['anchor_text'];
                foreach ([0, 1, 2, 8, 11] as $column) {
                    $t->assertSame($expected, $cells[$column], json_encode($row['anchor_text'], JSON_INVALID_UTF8_SUBSTITUTE) . ' column ' . $column);
                }
                $t->assertSame('-1.5', $cells[9], 'numbers stay numbers');
            }
            fclose($file);
            unlink($path);
        }

        $path = $write('writeXlsx', $rows);
        $zip = new ZipArchive();
        $zip->open($path);
        $sheet = new SimpleXMLElement((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        unlink($path);
        foreach ($sheet->sheetData->row as $row) {
            foreach ($row->c as $cell) {
                $t->assertSame('inlineStr', (string) $cell['t']);
                $t->assertTrue(!isset($cell->f), 'no formula');
            }
        }
        $t->assertSame($formulas[0], (string) $sheet->sheetData->row[1]->c[8]->is->t, 'XLSX keeps the text as it is');
    });
};
