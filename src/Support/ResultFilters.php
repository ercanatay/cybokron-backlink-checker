<?php

declare(strict_types=1);

namespace BacklinkChecker\Support;

use BacklinkChecker\Domain\Enum\LinkType;

/**
 * Values of the scan result filters with the catalog keys of their texts, for the filter and saved view forms.
 */
final class ResultFilters
{
    public const STATUSES = [
        'ok' => 'target_status.ok',
        'fetch_error' => 'target_status.fetch_error',
        'empty_body' => 'target_status.empty_body',
        'parse_error' => 'target_status.parse_error',
    ];

    public const LINK_TYPES = [
        LinkType::DOFOLLOW => 'link.dofollow',
        LinkType::NOFOLLOW => 'link.nofollow',
        LinkType::UGC => 'link.ugc',
        LinkType::SPONSORED => 'link.sponsored',
        LinkType::NONE => 'link.none',
    ];

    public const DEFAULT_SORT = 'id_desc';

    public const SORTS = [
        self::DEFAULT_SORT => 'sort.newest',
        'da_desc' => 'sort.da_desc',
        'da_asc' => 'sort.da_asc',
        'status_asc' => 'scan.status',
    ];

    private const FIELDS = [
        'sort' => ['scan.sort', self::SORTS],
        'status' => ['scan.status', self::STATUSES],
        'link_type' => ['result.link_type', self::LINK_TYPES],
        'search' => ['common.search', []],
    ];

    /**
     * Filters that differ from the default list, by field name. "text" is null when the value has no translation:
     * search text, and free text in views that were saved before the form had fixed choices.
     *
     * @param array<string, mixed> $filters
     * @return array<string, array{label: string, text: string|null, value: string}>
     */
    public static function active(array $filters): array
    {
        $active = [];
        foreach (self::FIELDS as $field => [$label, $texts]) {
            $value = is_scalar($filters[$field] ?? null) ? trim((string) $filters[$field]) : '';
            if ($value === '' || ($field === 'sort' && $value === self::DEFAULT_SORT)) {
                continue;
            }
            $active[$field] = ['label' => $label, 'text' => $texts[$value] ?? null, 'value' => $value];
        }

        return $active;
    }

    /**
     * Query string of the result list without the fields in $remove. Empty for the default list.
     *
     * @param array<string, mixed> $filters
     * @param array<int, string> $remove
     */
    public static function query(array $filters, array $remove = []): string
    {
        $values = array_map(
            static fn (array $filter): string => $filter['value'],
            array_diff_key(self::active($filters), array_flip($remove))
        );

        return $values === [] ? '' : '?' . http_build_query($values);
    }
}
