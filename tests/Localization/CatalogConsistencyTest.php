<?php

declare(strict_types=1);

use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $langDir = dirname(__DIR__, 2) . '/resources/lang';
    $files = glob($langDir . '/*.json') ?: [];

    $t->test('ten locale files exist', static function () use ($t, $files): void {
        $t->assertSame(10, count($files));
    });

    $t->test('all locale catalogs share same keys', static function () use ($t, $files): void {
        $base = null;
        foreach ($files as $file) {
            $decoded = json_decode((string) file_get_contents($file), true);
            $t->assertTrue(is_array($decoded), 'Invalid JSON in ' . basename($file));

            unset($decoded['_meta']);
            $keys = array_keys($decoded);
            sort($keys);

            if ($base === null) {
                $base = $keys;
                continue;
            }

            $t->assertSame($base, $keys, 'Key mismatch in ' . basename($file));
        }
    });

    $t->test('translations keep the placeholders of the en-US text', static function () use ($t, $files, $langDir): void {
        $base = json_decode((string) file_get_contents($langDir . '/en-US.json'), true);
        $placeholders = static function (string $message): array {
            preg_match_all('/\{([^}]*)\}/', $message, $matches);
            sort($matches[1]);

            return $matches[1];
        };

        foreach ($files as $file) {
            $locale = basename($file, '.json');
            $decoded = json_decode((string) file_get_contents($file), true);
            unset($decoded['_meta']);

            foreach ($decoded as $key => $message) {
                $expected = $placeholders((string) $base[$key]);
                $label = $locale . ' ' . $key;
                $t->assertSame($expected, $placeholders((string) $message), 'Placeholder mismatch in ' . $label);
                if ($expected === []) {
                    continue;
                }

                // A straight apostrophe quotes the following text in ICU messages.
                $t->assertTrue(!str_contains((string) $message, "'"), 'Straight apostrophe in ' . $label);
                $values = array_combine($expected, array_map(static fn (string $name): string => '<' . $name . '>', $expected));
                $formatted = MessageFormatter::formatMessage($locale, (string) $message, $values);
                foreach ($values as $value) {
                    $t->assertTrue(is_string($formatted) && str_contains($formatted, $value), 'Placeholder is not replaced in ' . $label);
                }
            }
        }
    });

    $t->test('known mistranslations do not come back', static function () use ($t, $langDir): void {
        $wrong = [
            // "Last apply" and "Update apply" translated with the word for a computer program or a use.
            'tr-TR' => ['updater.last_apply' => 'uygulama', 'updater.last_apply_error' => 'uygulama', 'updater.apply_enqueued' => 'uygulama', 'scan.submit' => 'Tarama kuyruğa', 'footer.powered' => 'destek'],
            'de-DE' => ['updater.last_apply' => 'Anwendung', 'updater.last_apply_error' => 'Anwendung', 'updater.apply_enqueued' => 'Anwendung', 'settings.telemetry' => 'Opt-in', 'errors.csrf' => 'Sicherheits-Token', 'status.queued' => 'In Warteschlange'],
            'es-ES' => ['updater.last_apply' => 'aplicación', 'updater.last_apply_error' => 'aplicación', 'updater.apply_enqueued' => 'Aplicación', 'settings.telemetry' => 'opcional'],
            'fr-FR' => ['updater.last_apply' => 'application', 'updater.last_apply_error' => 'application', 'updater.apply_enqueued' => 'Application', 'settings.retention_days' => 'rétention'],
            'it-IT' => ['updater.last_apply' => 'applicazione', 'updater.last_apply_error' => 'applicazione', 'updater.apply_enqueued' => 'Applicazione', 'api.scopes' => 'Scopes'],
            'pt-BR' => ['updater.last_apply' => 'aplicação', 'updater.last_apply_error' => 'aplicação', 'updater.apply_enqueued' => 'Aplicação', 'api.scopes_hint' => 'os que este token'],
            'nl-NL' => ['updater.last_apply' => 'toepassing', 'updater.last_apply_error' => 'toepassing', 'updater.apply_enqueued' => 'toepassing', 'updater.job_pending' => 'of die wordt'],
            'ru-RU' => ['updater.last_apply' => 'применение', 'updater.last_apply_error' => 'применения', 'nav.api_tokens' => 'API т', 'api.token' => 'API т', 'result.http_status' => 'HTTP с'],
            'ar-SA' => ['updater.last_apply' => 'تطبيق', 'updater.last_apply_error' => 'تطبيق', 'updater.apply_enqueued' => 'تطبيق', 'updater.branch_commit' => 'الالتزام'],
        ];
        foreach ($wrong as $locale => $texts) {
            $decoded = json_decode((string) file_get_contents($langDir . '/' . $locale . '.json'), true);
            foreach ($texts as $key => $text) {
                $t->assertTrue(!str_contains((string) $decoded[$key], $text), $locale . ' ' . $key . ': ' . $decoded[$key]);
            }
        }
        // One word for the queue on every page.
        $t->assertTrue(!str_contains((string) file_get_contents($langDir . '/ar-SA.json'), 'قائمة الانتظار'));
    });

    $t->test('ar-SA is marked as rtl', static function () use ($t, $langDir): void {
        $decoded = json_decode((string) file_get_contents($langDir . '/ar-SA.json'), true);
        $t->assertTrue((bool) ($decoded['_meta']['rtl'] ?? false));
    });
};
