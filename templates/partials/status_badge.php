<?php
/**
 * Scan status.
 *
 * @var string $status Value of ScanStatus
 */
$icons = ['queued' => 'clock', 'running' => 'clock', 'completed' => 'check', 'failed' => 'cross', 'cancelled' => 'ban'];
?>
<span class="badge <?= $e($status) ?>"><?= $partial('icon', ['name' => $icons[$status] ?? 'clock']) ?><?= $e($t('status.' . $status)) ?></span>
