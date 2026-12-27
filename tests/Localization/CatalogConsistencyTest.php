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

    $t->test('ar-SA is marked as rtl', static function () use ($t, $langDir): void {
        $decoded = json_decode((string) file_get_contents($langDir . '/ar-SA.json'), true);
        $t->assertTrue((bool) ($decoded['_meta']['rtl'] ?? false));
    });
};
