<?php
/**
 * Updater state and actions, for administrators only.
 *
 * @var array<string, mixed> $config UpdaterService::config()
 * @var array<string, mixed> $state UpdaterService::state()
 */
// Release tags start with "v", the texts already say "version".
$current = ltrim($state['current_version'], 'v');
$latest = ltrim($state['latest_version'], 'v');
$commit = implode('@', array_filter([$state['current_branch'], substr($state['current_commit'], 0, 12)]));
$statusLabel = static fn (string $status): string => $t($status === 'failed' ? 'status.failed' : 'updater.status.' . $status);
$runs = [
    'updater.last_check' => [$state['last_checked_at'], $state['last_check_status']],
    'updater.last_apply' => [$state['last_apply_at'], $state['last_apply_status']],
];
?>
<section class="panel pad" id="updater">
  <div class="panel-h"><h2><?= $e($t('updater.title')) ?></h2></div>
  <div style="display:grid;gap:var(--s5);grid-template-columns:minmax(0,1fr)">
    <?php if ($state['update_available']): ?>
      <?= $partial('flash', [
          'type' => 'info',
          'message' => $t('updater.update_available'),
          'detail' => $latest !== '' && $current !== '' ? $t('updater.available_detail', ['latest' => $latest, 'current' => $current]) : null,
      ]) ?>
    <?php endif; ?>
    <?php if ($state['restart_required']): ?>
      <?= $partial('flash', ['type' => 'warn', 'message' => $t('updater.restart_required')]) ?>
    <?php endif; ?>
    <?php foreach (['last_check_error', 'last_apply_error'] as $error): ?>
      <?php if (!empty($state[$error])): ?>
        <?= $partial('flash', ['type' => 'error', 'message' => $t('updater.' . $error), 'detail' => $state[$error], 'technical' => true]) ?>
      <?php endif; ?>
    <?php endforeach; ?>
    <dl class="facts">
      <div><dt><?= $e($t('updater.current_version')) ?></dt><dd class="mono" dir="ltr"><?= $current !== '' ? $e($current) : $partial('not_available') ?></dd></div>
      <div><dt><?= $e($t('updater.latest_version')) ?></dt><dd class="mono" dir="ltr"><?= $latest !== '' ? $e($latest) : $partial('not_available') ?><?php if ($state['latest_commit'] !== ''): ?><br><span class="muted"><?= $e(substr($state['latest_commit'], 0, 12)) ?></span><?php endif; ?></dd></div>
      <div><dt><?= $e($t('updater.branch_commit')) ?></dt><dd class="mono break" dir="ltr"><?= $commit !== '' ? $e($commit) : $partial('not_available') ?></dd></div>
      <div><dt><?= $e($t('updater.interval_minutes')) ?></dt><dd><?= (int) $config['interval_minutes'] ?></dd></div>
      <?php foreach ($runs as $label => [$time, $status]): ?>
        <div><dt><?= $e($t($label)) ?></dt><dd><?= $time !== '' ? $format->time($time) : $partial('not_available') ?><?php if ($status !== ''): ?><br><span class="muted"><?= $e($statusLabel($status)) ?></span><?php endif; ?></dd></div>
      <?php endforeach; ?>
      <div><dt><?= $e($t('updater.enabled')) ?></dt><dd><?= $e($t($config['enabled'] ? 'common.yes' : 'common.no')) ?></dd></div>
    </dl>
    <div class="actions">
      <form method="post" action="/settings/updater/check">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
        <button type="submit" class="btn quiet"><?= $e($t('updater.check_now')) ?></button>
      </form>
      <form method="post" action="/settings/updater/apply" id="updater-apply">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
        <input type="hidden" name="commit" value="<?= $e($state['latest_commit']) ?>">
        <button type="submit" class="btn<?= $state['update_available'] ? '' : ' quiet' ?>" data-confirm="updater-confirm"><?= $e($t('updater.apply_now')) ?></button>
      </form>
      <?php if ($state['latest_url'] !== ''): ?>
        <span style="display:inline-flex;align-items:center;min-height:44px"><a href="<?= $e($state['latest_url']) ?>" target="_blank" rel="noopener noreferrer" style="display:inline-flex;gap:6px;align-items:center;min-height:44px"><?= $e($t('updater.latest_release_link')) ?><?= $partial('icon', ['name' => 'external']) ?><span class="sr"><?= $e($t('a11y.new_tab')) ?></span></a></span>
      <?php endif; ?>
    </div>
  </div>
</section>
<?= $partial('confirm_dialog', [
    'id' => 'updater-confirm',
    'formId' => 'updater-apply',
    'heading' => $latest !== '' ? $t('updater.confirm_title', ['latest' => $latest]) : $t('updater.apply_now'),
    'body' => $current !== '' ? $t('updater.confirm_body', ['current' => $current]) : $t('updater.confirm_body_unknown'),
    'keepLabel' => $t('updater.not_now'),
    'confirmLabel' => $t('updater.apply_now'),
]) ?>
