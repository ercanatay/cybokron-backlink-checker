<?php

declare(strict_types=1);

use BacklinkChecker\Support\ResultFilters;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $t->test('active filters skip defaults and keep unknown values as text', static function () use ($t): void {
        $t->assertSame([], ResultFilters::active([]));
        $t->assertSame([], ResultFilters::active(['status' => '', 'link_type' => null, 'search' => ' ', 'sort' => 'id_desc']));
        $t->assertSame([
            'sort' => ['label' => 'scan.sort', 'text' => 'sort.da_desc', 'value' => 'da_desc'],
            'status' => ['label' => 'scan.status', 'text' => null, 'value' => '404'],
            'link_type' => ['label' => 'result.link_type', 'text' => 'link.ugc', 'value' => 'ugc'],
            'search' => ['label' => 'common.search', 'text' => null, 'value' => '0'],
        ], ResultFilters::active(['search' => '0', 'link_type' => 'ugc', 'status' => 404, 'sort' => 'da_desc']));
        $t->assertSame([], ResultFilters::active(['status' => ['ok'], 'search' => ['x' => 'y']]));
    });

    $t->test('query keeps the other active filters and drops defaults', static function () use ($t): void {
        $filters = ['status' => 'fetch_error', 'link_type' => 'ugc', 'search' => 'a&b=c d', 'sort' => 'da_asc'];
        $t->assertSame('?sort=da_asc&status=fetch_error&link_type=ugc&search=a%26b%3Dc+d', ResultFilters::query($filters));
        $t->assertSame('?sort=da_asc&link_type=ugc', ResultFilters::query($filters, ['status', 'search']));
        $t->assertSame('', ResultFilters::query(['status' => 'ok', 'link_type' => '', 'search' => '', 'sort' => 'id_desc'], ['status']));
    });

    $t->test('filter texts exist in the catalog', static function () use ($t): void {
        $catalog = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/lang/en-US.json'), true);
        foreach (ResultFilters::STATUSES + ResultFilters::LINK_TYPES + ResultFilters::SORTS as $key) {
            $t->assertTrue(isset($catalog[$key]), $key);
        }
        foreach (ResultFilters::active(['sort' => 'x', 'status' => 'x', 'link_type' => 'x', 'search' => 'x']) as $filter) {
            $t->assertTrue(isset($catalog[$filter['label']]), $filter['label']);
        }
    });
};
