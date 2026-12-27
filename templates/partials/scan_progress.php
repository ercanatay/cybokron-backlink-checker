<?php
/**
 * Progress bar and count of a scan. The bar turns grey when the scan stopped early.
 *
 * @var array<string, mixed> $scan
 */
$total = (int) $scan['total_targets'];
$processed = (int) $scan['processed_targets'];
$stopped = in_array($scan['status'], ['failed', 'cancelled'], true) ? ' class="stopped"' : '';
?>
<span class="prog"><progress max="<?= max(1, $total) ?>" value="<?= $processed ?>"<?= $stopped ?> aria-label="<?= $e($t('scan.processed_targets')) ?>"></progress><span><?= $processed ?> / <?= $total ?></span></span>
