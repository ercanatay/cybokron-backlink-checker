<?php

declare(strict_types=1);

namespace BacklinkChecker\Support;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use NumberFormatter;

/**
 * Locale-aware output helpers for the templates. Methods documented as HTML return escaped markup, all others plain text.
 */
final class ViewFormatter
{
    private const LOCALE_NAMES = [
        'en-US' => 'English (US)',
        'tr-TR' => 'Türkçe',
        'es-ES' => 'Español',
        'fr-FR' => 'Français',
        'de-DE' => 'Deutsch',
        'it-IT' => 'Italiano',
        'pt-BR' => 'Português (Brasil)',
        'nl-NL' => 'Nederlands',
        'ru-RU' => 'Русский',
        'ar-SA' => 'العربية',
    ];

    private readonly string $formatLocale;

    public function __construct(private readonly string $locale)
    {
        // Without these settings ar-SA prints Eastern Arabic digits.
        $this->formatLocale = str_starts_with($locale, 'ar') ? $locale . '-u-ca-gregory-nu-latn' : $locale;
    }

    /**
     * HTML: escaped text, safe in element content and quoted attributes.
     */
    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Where a notification goes, without the part that lets a reader use the address: the path of a Slack or webhook
     * URL works like a password.
     */
    public static function maskDestination(string $destination): string
    {
        $host = parse_url($destination, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            return $host . '/…';
        }
        $at = strrpos($destination, '@');

        return $at === false ? '…' : '…' . substr($destination, $at);
    }

    /**
     * HTML: address, email or RRULE that wraps after "/ ? & ; @" and before a dot instead of inside a word.
     */
    public static function breakable(string $value): string
    {
        return implode('<wbr>', array_map(
            self::escape(...),
            preg_split('~(?<=[/?&;@])(?!/)|(?=\.)~', $value) ?: [$value]
        ));
    }

    /**
     * Wraps user text in U+2068/U+2069 so that it keeps its own direction inside a translated sentence.
     */
    public static function isolate(string $value): string
    {
        return "\u{2068}" . $value . "\u{2069}";
    }

    /**
     * Name of a language in that language, the same in every catalog.
     */
    public static function localeName(string $locale): string
    {
        return self::LOCALE_NAMES[$locale] ?? $locale;
    }

    /**
     * HTML: <time> element in UTC. Empty for a missing date, the escaped input for an unreadable one.
     */
    public function time(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }

        try {
            $date = (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            return self::escape($value);
        }

        // The line may only wrap between the date and the time.
        $text = (string) preg_replace('/\s(?!\d{1,2}:\d{2})/u', "\u{00A0}", $this->dateTime($date));

        return '<time datetime="' . $date->format('Y-m-d\TH:i:s\Z') . '">' . self::escape($text) . '</time>';
    }

    /**
     * Number in the locale's format, ungrouped, with at most one decimal.
     */
    public function number(int|float $value): string
    {
        $formatter = new NumberFormatter($this->formatLocale, NumberFormatter::DECIMAL);
        $formatter->setAttribute(NumberFormatter::GROUPING_USED, 0);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 1);

        return (string) $formatter->format(round($value, 1));
    }

    /**
     * Signed change. Zero has no sign.
     */
    public function delta(int|float $value): string
    {
        $value = round($value, 1);
        $sign = $value < 0 ? "\u{2212}" : ($value > 0 ? '+' : '');

        return $sign . $this->number(abs($value));
    }

    private function dateTime(DateTimeImmutable $date): string
    {
        $pattern = str_starts_with($this->locale, 'en')
            ? 'd MMM y, HH:mm'
            : (new IntlDatePatternGenerator($this->formatLocale))->getBestPattern('dMMMyHHmm');
        $formatter = new IntlDateFormatter($this->formatLocale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, (string) $pattern);

        return $formatter->format($date) . ' UTC';
    }
}
