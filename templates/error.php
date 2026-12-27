<?php
/**
 * @var int $status
 * @var string $title
 * @var string $message
 * @var string|null $reference Correlation id for support
 */
$prefix = $t('errors.code_prefix', ['code' => (string) $status]);
?>
<?= $partial('head', ['title' => $prefix . ' ' . $title]) ?>
<body class="app">
<?= $partial('skip_link') ?>
<main id="main" class="errpage">
  <div class="errcard">
    <div class="brand"><?= $partial('logo', ['surface' => 'surface']) ?><span><?= $e($t('app.name')) ?></span></div>
    <p class="code" aria-hidden="true"><?= $status ?></p>
    <div style="display:grid;gap:8px">
      <h1><span class="sr"><?= $e($prefix) ?> </span><?= $e($title) ?></h1>
      <p><?= $e($message) ?></p>
      <?php if ($status === 403): ?>
        <p class="muted"><?= $e($t('errors.forbidden_help')) ?></p>
      <?php endif; ?>
    </div>
    <?php if ($reference !== null): ?>
      <dl class="facts" style="grid-template-columns:minmax(0,1fr)"><div><dt><?= $e($t('errors.reference')) ?></dt><dd class="mono break" dir="ltr"><?= $e($reference) ?></dd></div></dl>
    <?php endif; ?>
    <div class="actions">
      <?php if ($status === 429): ?>
        <a href="/login" class="btn"><?= $e($t('errors.to_login')) ?></a>
      <?php else: ?>
        <a href="/dashboard" class="btn"><?= $e($t('errors.to_dashboard')) ?></a>
      <?php endif; ?>
    </div>
  </div>
</main>
<?= $partial('foot') ?>
</body>
</html>
