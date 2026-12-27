<?php

declare(strict_types=1);

use BacklinkChecker\Support\ViewFormatter;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $t->test('dates follow the locale and stay in UTC', static function () use ($t): void {
        // "_" stands for the no-break space that keeps the date on one line.
        $cases = [
            'en-US' => '14_Dec_2026, 09:20_UTC',
            'de-DE' => '14._Dez._2026, 09:20_UTC',
            'ru-RU' => '14_дек._2026_г., 09:20_UTC',
            'ar-SA' => '14_ديسمبر_2026، 09:20_UTC',
        ];
        foreach ($cases as $locale => $text) {
            $expected = '<time datetime="2026-12-14T09:20:00Z">' . str_replace('_', "\u{00A0}", $text) . '</time>';
            $t->assertSame($expected, (new ViewFormatter($locale))->time('2026-12-14T09:20:00+00:00'), $locale);
            $t->assertSame($expected, (new ViewFormatter($locale))->time('2026-12-14T12:20:00+03:00'), $locale . ' with offset');
            $t->assertSame($expected, (new ViewFormatter($locale))->time('2026-12-14 09:20:00'), $locale . ' without offset');
        }

        $format = new ViewFormatter('en-US');
        $t->assertSame('', $format->time(null));
        $t->assertSame('', $format->time(''));
        $t->assertSame('&lt;b&gt;never', $format->time('<b>never'));
    });

    $t->test('numbers and changes follow the locale', static function () use ($t): void {
        $en = new ViewFormatter('en-US');
        $t->assertSame('1280', $en->number(1280));
        $t->assertSame('45.7', $en->number(45.66));
        $t->assertSame('+18', $en->delta(18));
        $t->assertSame("\u{2212}1.4", $en->delta(-1.44));
        $t->assertSame('0', $en->delta(-0.04), 'a rounded zero has no sign');
        $t->assertSame("\u{2212}1,4", (new ViewFormatter('ru-RU'))->delta(-1.4));
        $t->assertSame("\u{2212}1.4", (new ViewFormatter('ar-SA'))->delta(-1.4), 'Latin digits in Arabic');
    });

    $t->test('addresses break at separators and stay escaped', static function () use ($t): void {
        $t->assertSame('https://<wbr>a<wbr>.example/<wbr>b?<wbr>c=1&amp;<wbr>d=2', ViewFormatter::breakable('https://a.example/b?c=1&d=2'));
        $t->assertSame('a@<wbr>b<wbr>.example', ViewFormatter::breakable('a@b.example'));
        $t->assertSame('FREQ=HOURLY;<wbr>INTERVAL=24', ViewFormatter::breakable('FREQ=HOURLY;INTERVAL=24'));
        $t->assertSame('&lt;script&gt;alert(&quot;1&quot;)&lt;/<wbr>script&gt;', ViewFormatter::breakable('<script>alert("1")</script>'));
        $t->assertSame('', ViewFormatter::breakable(''));
    });

    $t->test('user text is isolated and escaped', static function () use ($t): void {
        $t->assertSame("\u{2068}Acme Inc.\u{2069}", ViewFormatter::isolate('Acme Inc.'));
        $t->assertSame('&lt;a href=&#039;x&#039;&gt;&amp;&quot;', ViewFormatter::escape("<a href='x'>&\""));
        $t->assertSame("a\u{FFFD}", ViewFormatter::escape("a\xFF"), 'invalid UTF-8 does not empty the text');
    });

    $t->test('every catalog language has a name', static function () use ($t): void {
        foreach (glob(dirname(__DIR__, 2) . '/resources/lang/*.json') ?: [] as $file) {
            $locale = basename($file, '.json');
            $t->assertTrue(ViewFormatter::localeName($locale) !== $locale, $locale);
        }
        $t->assertSame('Türkçe', ViewFormatter::localeName('tr-TR'));
        $t->assertSame('xx-XX', ViewFormatter::localeName('xx-XX'));
    });

    $t->test('masked destination keeps the host only', static function () use ($t): void {
        foreach ([
            'https://hooks.slack.com/services/T0/B0/secret' => 'hooks.slack.com/…',
            'https://user:secret@example.com:8443/x?key=secret' => 'example.com/…',
            'ada@example.com' => '…@example.com',
            'secret' => '…',
            '' => '…',
        ] as $destination => $expected) {
            $t->assertSame($expected, ViewFormatter::maskDestination($destination));
        }
    });
};
