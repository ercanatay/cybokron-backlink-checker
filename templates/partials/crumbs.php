<?php
/**
 * Breadcrumb after the dashboard link. The last item is the current page.
 *
 * @var array<int, array{label: string, href?: string}> $items
 */
$last = array_key_last($items);
?>
<nav aria-label="<?= $e($t('a11y.breadcrumb')) ?>">
  <ol class="crumbs break">
    <li><a href="/dashboard"><?= $e($t('nav.dashboard')) ?></a></li>
    <?php foreach ($items as $index => $item): ?>
      <?php $current = $index === $last ? ' aria-current="page"' : ''; ?>
      <li><?= $partial('icon', ['name' => 'chevron']) ?><?php if (isset($item['href'])): ?><a href="<?= $e($item['href']) ?>"<?= $current ?>><bdi><?= $e($item['label']) ?></bdi></a><?php else: ?><span<?= $current ?>><bdi><?= $e($item['label']) ?></bdi></span><?php endif; ?></li>
    <?php endforeach; ?>
  </ol>
</nav>
