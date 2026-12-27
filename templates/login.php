<?= $partial('head') ?>
<body class="app">
<?= $partial('skip_link') ?>
<div class="login">
  <header class="login-art">
    <svg class="rings" viewBox="0 0 900 900" fill="none" aria-hidden="true"><g stroke="#26304D" stroke-width="1.5"><circle cx="450" cy="450" r="430"></circle><circle cx="450" cy="450" r="330"></circle><circle cx="450" cy="450" r="230"></circle></g><circle cx="450" cy="450" r="130" stroke="#4F46E5" stroke-width="44"></circle><circle cx="450" cy="450" r="36" fill="#6366F1"></circle><g stroke="#22D3EE" stroke-width="1.5" opacity=".55"><path d="M146 146 358 358M450 20v278M250 734 370 554"></path><path class="m-hide" d="M120 560 322 478"></path></g><g fill="#22D3EE"><circle cx="146" cy="146" r="12"></circle><circle class="m-hide" cx="120" cy="560" r="8"></circle><circle cx="450" cy="20" r="8"></circle><circle cx="250" cy="734" r="14"></circle></g><g fill="#A3ADC4"><circle cx="217" cy="217" r="5"></circle><circle class="m-hide" cx="221" cy="519" r="5"></circle><circle cx="450" cy="120" r="5"></circle></g></svg>
    <div class="brand"><p style="display:grid;gap:14px"><?= $partial('logo', ['surface' => 'ink']) ?><span><?= $e($t('app.name')) ?></span></p></div>
  </header>
  <main id="main" class="login-main">
    <section class="login-card" aria-label="<?= $e($t('auth.login_title')) ?>">
      <div style="display:grid;gap:8px">
        <h1><?= $e($t('auth.login_title')) ?></h1>
        <p class="muted"><?= $e($t('auth.login_hint')) ?></p>
      </div>
      <?php if (!empty($error)): ?>
        <?= $partial('flash', ['type' => 'error', 'message' => $error]) ?>
      <?php endif; ?>
      <form method="post" action="/login">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
        <div class="f">
          <label for="email"><?= $e($t('auth.email')) ?></label>
          <input id="email" type="email" name="email" autocomplete="username" required autofocus dir="ltr">
        </div>
        <div class="f">
          <label for="password"><?= $e($t('auth.password')) ?></label>
          <input id="password" type="password" name="password" autocomplete="current-password" required dir="ltr">
        </div>
        <button type="submit" class="btn"><span data-label><?= $e($t('auth.submit')) ?></span></button>
      </form>
    </section>
  </main>
</div>
<?= $partial('form_submit_feedback') ?>
</body>
</html>
