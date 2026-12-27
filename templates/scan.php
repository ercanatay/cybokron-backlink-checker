<?php

use BacklinkChecker\Support\ResultFilters;

/**
 * @var array<string, mixed> $project
 * @var array<string, mixed> $scan
 * @var bool $canEdit May cancel the scan
 * @var array<int, array<string, mixed>> $results Results that match $filters
 * @var array<string, mixed> $trend ScanService::trendAgainstPrevious()
 * @var array{status: string, link_type: string, search: string, sort: string} $filters
 * @var array{type: string, message: string}|null $flash
 */
$id = (int) $scan['id'];
$path = '/scans/' . $id;
$status = (string) $scan['status'];
$processed = (int) $scan['processed_targets'];
$canCancel = $canEdit && in_array($status, ['queued', 'running'], true);
// Sorting hides no result, so it is neither listed nor cleared with the filters.
$activeFilters = array_diff_key(ResultFilters::active($filters), ['sort' => true]);
$emptyHelp = match (true) {
    $processed > 0 => $activeFilters !== [] ? 'scan.no_match_help' : null,
    $status === 'queued' => 'scan.queued_help',
    in_array($status, ['failed', 'cancelled'], true) => 'scan.none_help',
    default => null,
};
$isSet = static fn (mixed $value): bool => $value !== null && $value !== '';
$notAvailable = $partial('not_available');
$options = static function (array $texts, string $selected) use ($e, $t): string {
    $html = '';
    foreach ($texts as $value => $label) {
        $html .= '<option value="' . $e($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . $e($t($label)) . '</option>';
    }

    return $html;
};
$delta = static function (int|float $value) use ($format, $partial): string {
    $change = round($value, 1);
    $direction = $change > 0 ? 'up' : ($change < 0 ? 'down' : '');

    return '<span class="' . rtrim('delta ' . $direction) . '">' . ($direction !== '' ? $partial('icon', ['name' => 'arrow-' . $direction]) : '')
        . '<span dir="ltr">' . $format->delta($value) . '</span></span>';
};
$noindex = static fn (mixed $value): string => (int) $value === 1
    ? '<span class="badge warn">' . $e($t('common.yes')) . '</span>'
    : $e($t('common.no'));
// Column widths in percent; "num" columns are aligned to the end.
$columns = [
    'result.url' => [15.2, ''],
    'result.final_url' => [17.8, ''],
    'result.http_status' => [6, ''],
    'result.noindex' => [7, ''],
    'result.x_robots' => [7, ''],
    'result.backlink' => [7, ''],
    'result.link_type' => [8, ''],
    'result.anchor' => [12, ''],
    'result.da' => [5.5, ' class="num"'],
    'result.pa' => [5.5, ' class="num"'],
    'result.error' => [9, ''],
];
?>
<?= $partial('head', ['title' => $t('scan.details') . ' #' . $id]) ?>
<body class="app">
<?= $partial('skip_link') ?>
<?= $partial('topbar') ?>
<main id="main" class="wrap">
  <div class="pagehead">
    <div>
      <?= $partial('crumbs', ['items' => [['label' => $project['name'], 'href' => '/projects/' . (int) $project['id']], ['label' => '#' . $id]]]) ?>
      <h1><?= $e($t('scan.details')) ?> <span dir="ltr">#<?= $id ?></span></h1>
      <p class="sub"><span class="break"><bdi><?= $e($project['name']) ?></bdi></span><span class="mono break" dir="ltr"><?= $format->breakable($scan['root_domain']) ?></span></p>
    </div>
    <div class="headtools">
      <div class="export" role="group" aria-labelledby="export-label">
        <span class="lbl" id="export-label"><?= $e($t('scan.export')) ?></span>
        <div class="export-set">
          <?php foreach (['csv', 'txt', 'xlsx', 'json'] as $type): ?>
            <a href="<?= $path ?>/export?format=<?= $type ?>"><?= $e($t('export.' . $type)) ?></a>
          <?php endforeach; ?>
        </div>
      </div>
      <?php if ($canCancel): ?>
        <form method="post" action="<?= $path ?>/cancel" id="scan-cancel">
          <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
          <button type="submit" class="btn danger" data-confirm="cancel-confirm"><?= $partial('icon', ['name' => 'ban']) ?><span data-label><?= $e($t('scan.cancel')) ?></span></button>
        </form>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($flash !== null): ?>
    <?= $partial('flash', $flash) ?>
  <?php endif; ?>

  <div class="summary-pair">
    <section class="panel pad">
      <div class="panel-h"><h2><?= $e($t('scan.summary')) ?></h2></div>
      <?php if ($status === 'failed'): ?>
        <?= $partial('flash', ['type' => 'error', 'message' => $t('scan.failed_title'), 'detail' => $scan['error_summary'] ?: null, 'technical' => true]) ?>
      <?php endif; ?>
      <dl class="facts">
        <div><dt><?= $e($t('scan.status')) ?></dt><dd><?= $partial('status_badge', ['status' => $status]) ?></dd></div>
        <div><dt><?= $e($t('scan.total_targets')) ?></dt><dd class="big"><?= (int) $scan['total_targets'] ?></dd></div>
        <div class="wide" style="grid-column:span 2"><dt><?= $e($t('scan.processed_targets')) ?></dt><dd><?= $partial('scan_progress', ['scan' => $scan]) ?></dd></div>
        <div style="grid-column:span 2"><dt><?= $e($t('scan.created_at')) ?></dt><dd><?= $format->time($scan['created_at']) ?></dd></div>
        <div style="grid-column:span 2"><dt><?= $e($t('scan.finished_at')) ?></dt><dd><?= $format->time($scan['finished_at']) ?: $notAvailable ?></dd></div>
      </dl>
    </section>
    <?php // Without a saved result every value would look like a large drop. ?>
    <?php if ($trend['has_previous'] && $trend['current_total'] > 0): ?>
      <section class="panel pad">
        <div class="panel-h"><h2><?= $e($t('scan.trend')) ?></h2></div>
        <dl class="facts" style="grid-template-columns:repeat(auto-fit,minmax(120px,1fr))">
          <div><dt><?= $e($t('scan.previous')) ?></dt><dd class="big"><a href="/scans/<?= (int) $trend['previous_scan_id'] ?>"><span dir="ltr">#<?= (int) $trend['previous_scan_id'] ?></span></a></dd></div>
          <div><dt><?= $e($t('scan.delta_backlinks')) ?></dt><dd class="big"><?= $delta($trend['delta_backlinks']) ?></dd></div>
          <div><dt><?= $e($t('scan.delta_avg_da')) ?></dt><dd class="big"><?= $delta($trend['delta_avg_da']) ?></dd></div>
        </dl>
      </section>
    <?php endif; ?>
  </div>

  <section class="panel pad">
    <h2><?= $e($t('scan.results')) ?></h2>
    <form method="get">
      <div class="filters">
        <div class="f">
          <label for="filter-status"><?= $e($t('scan.filter_status')) ?></label>
          <select id="filter-status" name="status"><?= $options(['' => 'scan.any_status'] + ResultFilters::STATUSES, $filters['status']) ?></select>
        </div>
        <div class="f">
          <label for="filter-link-type"><?= $e($t('scan.filter_link_type')) ?></label>
          <select id="filter-link-type" name="link_type"><?= $options(['' => 'scan.any_link_type'] + ResultFilters::LINK_TYPES, $filters['link_type']) ?></select>
        </div>
        <div class="f">
          <label for="filter-search"><?= $e($t('scan.filter_search')) ?></label>
          <input id="filter-search" name="search" type="search" value="<?= $e($filters['search']) ?>" dir="auto">
        </div>
        <div class="f">
          <label for="filter-sort"><?= $e($t('scan.sort')) ?></label>
          <select id="filter-sort" name="sort"><?= $options(ResultFilters::SORTS, $filters['sort']) ?></select>
        </div>
        <button type="submit" class="btn"><?= $e($t('common.search')) ?></button>
      </div>
    </form>
    <?php if ($activeFilters !== []): ?>
      <div class="active">
        <span class="muted"><?= $e($t('scan.active_filters')) ?></span>
        <?php foreach ($activeFilters as $field => $filter): ?>
          <a href="<?= $e($path . ResultFilters::query($filters, [$field])) ?>" class="chip"<?= $filter['text'] === null ? ' style="padding-block:6px"' : '' ?>><?php if ($filter['text'] !== null): ?><?= $e($t($filter['text'])) ?><?php else: ?><bdi class="break"><?= $e($filter['value']) ?></bdi><?php endif; ?><?= $partial('icon', ['name' => 'cross']) ?><span class="sr"> <?= $e($t('scan.remove_filter')) ?></span></a>
        <?php endforeach; ?>
        <a href="<?= $e($path . ResultFilters::query($filters, array_keys($activeFilters))) ?>"><?= $e($t('scan.clear_filters')) ?></a>
      </div>
    <?php endif; ?>
    <?php if ($results === []): ?>
      <div class="empty"><p><?= $e($t('scan.no_results')) ?></p><?php if ($emptyHelp !== null): ?><p class="muted"><?= $e($t($emptyHelp)) ?></p><?php endif; ?></div>
    <?php else: ?>
      <p class="muted small tablet-only"><?= $e($t('scan.scroll_hint')) ?></p>
      <div class="scroller tall" tabindex="0" role="region" aria-label="<?= $e($t('scan.results')) ?>">
        <table class="tbl stack results">
          <caption class="sr"><?= $e($t('scan.results')) ?></caption>
          <thead>
            <tr>
              <?php foreach ($columns as $label => [$width, $class]): ?>
                <th scope="col"<?= $class ?> style="width:<?= $width ?>%"><?= $e($t($label)) ?></th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($results as $row): ?>
              <tr>
                <td class="full lead" data-label="<?= $e($t('result.url')) ?>"><a href="<?= $e($row['source_url']) ?>" target="_blank" rel="noopener noreferrer"><span class="break" dir="ltr"><?= $format->breakable($row['source_domain'] ?: $row['source_url']) ?></span><?= $partial('icon', ['name' => 'external']) ?><span class="sr"> <?= $e($t('a11y.new_tab')) ?></span></a></td>
                <td class="full" data-label="<?= $e($t('result.final_url')) ?>"><?php if ($isSet($row['final_url'])): ?><span class="mono break" dir="ltr"><?= $format->breakable($row['final_url']) ?></span><?php else: ?><?= $notAvailable ?><?php endif; ?></td>
                <?php $httpStatus = (int) $row['http_status']; // 0 means that no response arrived ?>
                <td data-label="<?= $e($t('result.http_status')) ?>"><?php if ($httpStatus >= 400): ?><strong style="color:var(--danger)"><?= $httpStatus ?></strong><?php else: ?><?= $httpStatus ?: $notAvailable ?><?php endif; ?></td>
                <td data-label="<?= $e($t('result.noindex')) ?>"><?= $noindex($row['robots_noindex']) ?></td>
                <td data-label="<?= $e($t('result.x_robots')) ?>"><?= $noindex($row['x_robots_noindex']) ?></td>
                <td data-label="<?= $e($t('result.backlink')) ?>"><?php if ((int) $row['backlink_found'] === 1): ?><span class="badge yes"><?= $partial('icon', ['name' => 'check']) ?><?= $e($t('common.yes')) ?></span><?php else: ?><span class="badge no"><?= $partial('icon', ['name' => 'cross']) ?><?= $e($t('common.no')) ?></span><?php endif; ?></td>
                <td data-label="<?= $e($t('result.link_type')) ?>"><?= $e($t(ResultFilters::LINK_TYPES[$row['best_link_type']] ?? $row['best_link_type'])) ?></td>
                <td data-label="<?= $e($t('result.anchor')) ?>"><?php if ($isSet($row['anchor_text'])): ?><span class="break" dir="auto"><?= $format->breakable($row['anchor_text']) ?></span><?php else: ?><?= $notAvailable ?><?php endif; ?></td>
                <td class="num" data-label="<?= $e($t('result.da')) ?>"><?= $isSet($row['domain_authority']) ? $format->number((float) $row['domain_authority']) : $notAvailable ?></td>
                <td class="num" data-label="<?= $e($t('result.pa')) ?>"><?= $isSet($row['page_authority']) ? $format->number((float) $row['page_authority']) : $notAvailable ?></td>
                <?php if ($isSet($row['error_message'])): // The minimum width keeps short words whole when a long host name may break anywhere ?>
                  <td class="full" data-label="<?= $e($t('result.error')) ?>"><span class="break" style="display:inline-block;min-width:5.2em;color:var(--danger)" dir="ltr"><?= $format->breakable($row['error_message']) ?></span></td>
                <?php else: ?>
                  <td class="full none" data-label="<?= $e($t('result.error')) ?>"><?= $notAvailable ?></td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</main>
<?= $partial('foot') ?>
<?php if ($canCancel): ?>
  <?= $partial('confirm_dialog', [
      'id' => 'cancel-confirm',
      'formId' => 'scan-cancel',
      'heading' => $t('scan.cancel_confirm_title', ['id' => $id]),
      'body' => $t('scan.cancel_confirm_body', ['done' => $processed, 'total' => (int) $scan['total_targets']]),
      'keepLabel' => $t('scan.keep'),
      'confirmLabel' => $t('scan.cancel'),
      'danger' => true,
  ]) ?>
<?php endif; ?>
<?= $partial('form_submit_feedback') ?>
</body>
</html>
