<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Domain\Url\UrlNormalizer;
use BacklinkChecker\Exceptions\ValidationException;

/**
 * Rules for the root domain and targets of a scan, shared by scans and schedules.
 */
final class ScanInput
{
    public const MAX_URLS = 500;

    public static function rootDomain(UrlNormalizer $normalizer, string $rootDomain): string
    {
        $normalized = $normalizer->rootDomain($rootDomain);
        if ($normalized === '') {
            throw new ValidationException('Invalid root domain', ['message_key' => 'validation.root_domain']);
        }

        return $normalized;
    }

    /**
     * @param array<int, string> $rawUrls
     * @return array<int, string> Normalized URLs without duplicates
     */
    public static function urls(UrlNormalizer $normalizer, array $rawUrls): array
    {
        $urls = [];
        foreach ($rawUrls as $rawUrl) {
            $normalized = $normalizer->normalizeUrl($rawUrl);
            if ($normalized !== '') {
                $urls[$normalized] = $normalized;
            }
        }

        if ($urls === []) {
            throw new ValidationException('At least one valid URL is required', ['message_key' => 'validation.urls_required']);
        }
        if (count($urls) > self::MAX_URLS) {
            throw new ValidationException('Maximum 500 URLs per scan', ['message_key' => 'validation.urls_limit']);
        }

        return array_values($urls);
    }
}
