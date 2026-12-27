<?php
/**
 * @var array<int, array<string, mixed>> $projects
 * @var array<int, array<string, mixed>> $latestScans Scans of the first project
 * @var array{type: string, message: string}|null $flash
 * @var string|null $newToken Plain API token, only on the first page after its creation
 * @var string|null $error Problem with the submitted project
 * @var string|null $errorField Name of the project field that has the problem
 * @var array{name: string, root_domain: string, description: string} $projectForm
 * @var array{retention_days: int, telemetry_enabled: bool} $settingsForm
 * @var array{config: array<string, mixed>, state: array<string, mixed>}|null $updater Null unless the user is an administrator
 * @var bool $isAdmin Global administrator
 */
$invalid = static fn (string $field): string => $errorField === $field ? ' aria-invalid="true"' : '';
?>
<?= $partial('head', ['title' => $t('dashboard.title')]) ?>
<body class="app">
<?= $partial('skip_link') ?>
<?= $partial('topbar', ['onDashboard' => true]) ?>
<main id="main" class="wrap">
  <div class="pagehead">
    <div>
      <h1><?= $e($t('dashboard.title')) ?></h1>
      <p class="muted"><?= $e($t('dashboard.welcome', ['name' => $format->isolate((string) ($user['display_name'] ?? ''))])) ?></p>
    </div>
    <nav class="secnav" aria-label="<?= $e($t('nav.on_this_page')) ?>">
      <a href="#projects"><?= $e($t('nav.projects')) ?></a>
      <a href="#scans"><?= $e($t('dashboard.latest_scans')) ?></a>
      <a href="#settings"><?= $e($t('nav.settings')) ?></a>
      <a href="#api-tokens"><?= $e($t('nav.api_tokens')) ?></a>
      <?php if ($updater !== null): ?>
        <a href="#updater"><?= $e($t('updater.title')) ?></a>
      <?php endif; ?>
    </nav>
  </div>

  <?php if ($flash !== null): ?>
    <?= $partial('flash', $flash) ?>
  <?php endif; ?>

  <?php if ($newToken !== null): ?>
    <div class="token" role="alert">
      <p style="font-weight:600;color:var(--strong)"><?= $e($t('api.token_created')) ?></p>
      <div class="token-row">
        <code class="mono break" dir="ltr" id="new-token"><?= $e($newToken) ?></code>
        <?php /* Shown by the script below: it cannot work without JavaScript. */ ?>
        <button type="button" class="btn quiet" style="display:none" data-copy="new-token" data-copied="<?= $e($t('api.copied')) ?>"><?= $partial('icon', ['name' => 'copy']) ?><span data-label><?= $e($t('api.copy')) ?></span></button>
      </div>
    </div>
  <?php endif; ?>

  <section class="panel split" id="projects">
    <div class="pad">
      <div class="panel-h"><h2><?= $e($t('nav.projects')) ?></h2></div>
      <?php if ($projects === []): ?>
        <div class="empty"><p><?= $e($t('project.no_projects')) ?></p><p class="muted"><?= $e($t('project.empty_help')) ?></p></div>
      <?php else: ?>
        <table class="tbl stack projects">
          <caption class="sr"><?= $e($t('nav.projects')) ?></caption>
          <thead>
            <tr>
              <th scope="col" style="width:40%"><?= $e($t('project.name')) ?></th>
              <th scope="col" style="width:32%"><?= $e($t('project.root_domain')) ?></th>
              <th scope="col" style="width:14%"><?= $e($t('project.role')) ?></th>
              <th scope="col" style="width:14%"><?= $e($t('common.actions')) ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($projects as $project): ?>
              <tr>
                <td class="full" data-label="<?= $e($t('project.name')) ?>"><strong><bdi><?= $e($project['name']) ?></bdi></strong></td>
                <td data-label="<?= $e($t('project.root_domain')) ?>"><span class="mono break" dir="ltr"><?= $format->breakable($project['root_domain']) ?></span></td>
                <td data-label="<?= $e($t('project.role')) ?>"><span class="tag role"><?= $e($t('role.' . $project['membership_role'])) ?></span></td>
                <td class="act full" data-label="<?= $e($t('common.actions')) ?>"><a href="/projects/<?= (int) $project['id'] ?>"><?= $e($t('project.open')) ?><span class="sr"> <bdi><?= $e($project['name']) ?></bdi></span></a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <div class="add pad">
      <h3><?= $e($t('dashboard.create_project')) ?></h3>
      <?php if ($error !== null): ?>
        <?= $partial('flash', ['type' => 'error', 'message' => $error]) ?>
      <?php endif; ?>
      <form method="post" action="/projects">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
        <fieldset>
          <div class="f">
            <label for="project-name"><?= $e($t('project.name')) ?></label>
            <input id="project-name" type="text" name="name" value="<?= $e($projectForm['name']) ?>" required dir="auto"<?= $invalid('name') ?>>
          </div>
          <div class="f">
            <label for="project-root-domain"><?= $e($t('project.root_domain')) ?></label>
            <input id="project-root-domain" class="m" type="text" name="root_domain" value="<?= $e($projectForm['root_domain']) ?>" placeholder="example.com" required dir="ltr" aria-describedby="project-root-domain-hint"<?= $invalid('root_domain') ?>>
            <p class="hint" id="project-root-domain-hint"><?= $e($t('project.root_domain_hint')) ?></p>
          </div>
          <div class="f">
            <label for="project-description"><?= $e($t('project.description')) ?></label>
            <textarea id="project-description" name="description" rows="3" dir="auto"><?= $e($projectForm['description']) ?></textarea>
          </div>
          <div class="actions"><button type="submit" class="btn"><?= $e($t('project.create')) ?></button></div>
        </fieldset>
      </form>
    </div>
  </section>

  <section class="panel pad" id="scans">
    <div class="panel-h">
      <h2><?= $e($t('dashboard.latest_scans')) ?></h2>
      <?php if ($projects !== []): ?>
        <p class="muted small"><?= $e($t('dashboard.latest_scans_scope', ['project' => $format->isolate($projects[0]['name'])])) ?></p>
      <?php endif; ?>
    </div>
    <?php if ($latestScans === []): ?>
      <div class="empty"><p><?= $e($t('dashboard.no_scans')) ?></p><p class="muted"><?= $e($t('dashboard.no_scans_help')) ?></p></div>
    <?php else: ?>
      <table class="tbl stack">
        <caption class="sr"><?= $e($t('dashboard.latest_scans')) ?></caption>
        <thead>
          <tr>
            <th scope="col" style="width:14%"><?= $e($t('scan.id')) ?></th>
            <th scope="col" style="width:18%"><?= $e($t('scan.status')) ?></th>
            <th scope="col" class="num" style="width:14%"><?= $e($t('scan.total_targets')) ?></th>
            <th scope="col" style="width:28%"><?= $e($t('scan.processed_targets')) ?></th>
            <th scope="col" style="width:26%"><?= $e($t('scan.created_at')) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($latestScans as $scan): ?>
            <?php
            $total = (int) $scan['total_targets'];
            $processed = (int) $scan['processed_targets'];
            $stopped = in_array($scan['status'], ['failed', 'cancelled'], true) ? ' class="stopped"' : '';
            ?>
            <tr>
              <td data-label="<?= $e($t('scan.id')) ?>"><a href="/scans/<?= (int) $scan['id'] ?>"><span class="mono">#<?= (int) $scan['id'] ?></span></a></td>
              <td data-label="<?= $e($t('scan.status')) ?>"><?= $partial('status_badge', ['status' => $scan['status']]) ?></td>
              <td class="num" data-label="<?= $e($t('scan.total_targets')) ?>"><?= $total ?></td>
              <td data-label="<?= $e($t('scan.processed_targets')) ?>"><span class="prog"><progress max="<?= max(1, $total) ?>" value="<?= $processed ?>"<?= $stopped ?> aria-label="<?= $e($t('scan.processed_targets')) ?>"></progress><span><?= $processed ?> / <?= $total ?></span></span></td>
              <td class="full" data-label="<?= $e($t('scan.created_at')) ?>"><?= $format->time($scan['created_at']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <div class="pair">
    <section class="panel pad" id="settings">
      <div class="panel-h"><h2><?= $e($t('nav.settings')) ?></h2></div>
      <form method="post" action="/settings">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
        <fieldset>
          <div class="f">
            <label for="settings-locale"><?= $e($t('settings.locale')) ?></label>
            <select id="settings-locale" name="locale">
              <?php foreach ($supportedLocales as $supportedLocale): ?>
                <option value="<?= $e($supportedLocale) ?>"<?= $supportedLocale === $locale ? ' selected' : '' ?>><?= $e($format->localeName($supportedLocale)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="f">
            <label for="settings-retention"><?= $e($t('settings.retention_days')) ?></label>
            <input id="settings-retention" type="number" name="retention_days" value="<?= $settingsForm['retention_days'] ?>" <?= $isAdmin ? 'min="1" max="3650"' : 'readonly' ?> aria-describedby="settings-retention-hint">
            <p class="hint" id="settings-retention-hint"><?= $e($t($isAdmin ? 'settings.retention_hint' : 'settings.admin_only')) ?></p>
          </div>
          <label class="check"><input type="checkbox" name="telemetry" value="1"<?= $settingsForm['telemetry_enabled'] ? ' checked' : '' ?><?= $isAdmin ? '' : ' disabled' ?>><?= $e($t('settings.telemetry')) ?></label>
          <div class="actions"><button type="submit" class="btn"><?= $e($t('settings.save')) ?></button></div>
        </fieldset>
      </form>
    </section>

    <section class="panel pad" id="api-tokens">
      <div class="panel-h">
        <h2><?= $e($t('nav.api_tokens')) ?></h2>
        <p class="muted small"><?= $e($t('api.once')) ?></p>
      </div>
      <form method="post" action="/api-tokens">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
        <fieldset>
          <div class="f">
            <label for="api-token-name"><?= $e($t('api.name')) ?></label>
            <input id="api-token-name" type="text" name="name" required dir="auto">
          </div>
          <div class="f">
            <label for="api-token-scopes"><?= $e($t('api.scopes')) ?></label>
            <textarea id="api-token-scopes" class="m" name="scopes" rows="4" dir="ltr" aria-describedby="api-token-scopes-hint">scans:read, scans:write, projects:write, exports:read, schedules:write, webhooks:test</textarea>
            <p class="hint" id="api-token-scopes-hint"><?= $e($t('api.scopes_hint')) ?></p>
          </div>
          <div class="actions"><button type="submit" class="btn"><?= $e($t('api.create')) ?></button></div>
        </fieldset>
      </form>
    </section>
  </div>

  <?php if ($updater !== null): ?>
    <?= $partial('updater_panel', $updater) ?>
  <?php endif; ?>
</main>
<?= $partial('foot') ?>
<?= $partial('form_submit_feedback') ?>
<script>
  document.addEventListener('keydown', (event) => {
    if (event.key === '/' && document.activeElement.tagName !== 'INPUT' && document.activeElement.tagName !== 'TEXTAREA') {
      const firstInput = document.querySelector('input:not([type="hidden"]), textarea');
      if (firstInput) {
        event.preventDefault();
        firstInput.focus();
      }
    }
  });

  // The clipboard is only available on HTTPS and localhost.
  const copyButton = document.querySelector('[data-copy]');
  if (copyButton && navigator.clipboard) {
    const label = copyButton.querySelector('[data-label]');
    const copyText = label.textContent;
    const token = document.getElementById(copyButton.dataset.copy);
    let timer;
    copyButton.style.display = '';
    copyButton.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(token.textContent);
      } catch {
        // Blocked by the browser: select the token so that it can be copied by hand.
        getSelection().selectAllChildren(token);
        return;
      }
      label.textContent = copyButton.dataset.copied;
      clearTimeout(timer);
      timer = setTimeout(() => { label.textContent = copyText; }, 3000);
    });
  }
</script>
</body>
</html>
