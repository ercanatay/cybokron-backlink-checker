<?php
/**
 * Top bar of the signed-in pages.
 *
 * @var bool|null $onDashboard True on the dashboard itself
 */
// On a phone only the second part of the application name is shown.
[$brandLong, $brandShort] = explode(' ', $t('app.name'), 2);
?>
<header class="topbar">
  <div class="topbar-in">
    <div class="brand"><?= $partial('logo', ['surface' => 'ink']) ?><span><span class="long"><?= $e($brandLong) ?> </span><?= $e($brandShort) ?></span></div>
    <nav class="mainnav" aria-label="<?= $e($t('a11y.main_nav')) ?>">
      <a href="/dashboard"<?= !empty($onDashboard) ? ' aria-current="page"' : '' ?>><?= $e($t('nav.dashboard')) ?></a>
    </nav>
    <form method="post" action="/logout" class="logout">
      <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
      <button type="submit"><?= $partial('icon', ['name' => 'logout']) ?><span class="out-label" data-label><?= $e($t('nav.logout')) ?></span></button>
    </form>
  </div>
</header>
