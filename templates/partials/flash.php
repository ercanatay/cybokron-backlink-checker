<?php
/**
 * Message box.
 *
 * @var string $type success, error, warn or info
 * @var string $message
 * @var string|null $detail Second line
 * @var bool|null $technical True when the detail is an untranslated server message
 * @var string|null $icon Replaces the icon of the type
 * @var string|null $role Replaces the role of the type
 */
$icons = ['success' => 'check', 'error' => 'alert', 'warn' => 'alert', 'info' => 'arrow-down'];
$type = isset($icons[$type]) ? $type : 'info';
?>
<div class="flash <?= $type ?>" role="<?= $e($role ?? ($type === 'error' ? 'alert' : 'status')) ?>"><?= $partial('icon', ['name' => $icon ?? $icons[$type]]) ?><div><p><?= $e($message) ?></p><?php if (isset($detail)): ?><p<?= !empty($technical) ? ' class="mono break" dir="ltr"' : '' ?>><?= $e($detail) ?></p><?php endif; ?></div></div>
