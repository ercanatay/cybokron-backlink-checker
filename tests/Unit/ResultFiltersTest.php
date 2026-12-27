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
