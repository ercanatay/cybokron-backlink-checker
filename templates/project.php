<?php

use BacklinkChecker\Support\ResultFilters;
use BacklinkChecker\Support\ViewFormatter;

/**
 * @var array<string, mixed> $project
 * @var array<int, array<string, mixed>> $scans
 * @var array<int, array<string, mixed>> $members
 * @var array<int, array<string, mixed>> $notifications
 * @var array<int, array<string, mixed>> $savedViews Views of the signed-in user
 * @var array<int, array<string, mixed>> $schedules
 * @var bool $canEdit May queue scans and add schedules and notifications
 * @var bool $canManageMembers
 * @var array{type: string, message: string}|null $flash
 * @var string|null $errorField Id of the field that caused the error in $flash
 * @var string|null $newSecret Generated webhook secret, only on the first page after its creation
 */
$path = '/projects/' . (int) $project['id'];
$invalid = static fn (string $id): string => $errorField === $id ? ' aria-invalid="true"' : '';
$csrf = '<input type="hidden" name="_csrf" value="' . $e($csrfToken) . '">';
$locked = static fn (string $reason): string => $partial('flash', ['type' => 'warn', 'icon' => 'lock', 'role' => 'note', 'message' => $t($reason)]);
$disabled = static fn (bool $allowed): string => $allowed ? '' : ' disabled';
$filterTags = static function (string $json) use ($t): array {
    $filters = json_decode($json, true);

    return ResultFilters::active(is_array($filters) ? $filters : [])
        ?: ['sort' => ['label' => 'scan.sort', 'text' => ResultFilters::SORTS[ResultFilters::DEFAULT_SORT], 'value' => ResultFilters::DEFAULT_SORT]];
};
?>
<?= $partial('head', ['title' => $project['name']]) ?>
<body class="app">
<?= $partial('skip_link') ?>
<?= $partial('topbar') ?>
<main id="main" class="wrap">
  <div class="pagehead">
    <div>
      <?= $partial('crumbs', ['items' => [['label' => $project['name'], 'href' => $path]]]) ?>
      <h1 class="break"><bdi><?= $e($project['name']) ?></bdi></h1>
      <p class="sub"><span class="mono break" dir="ltr"><?= $format->breakable($project['root_domain']) ?></span></p>
    </div>
    <nav class="secnav" aria-label="<?= $e($t('nav.on_this_page')) ?>">
      <a href="#schedules"><?= $e($t('nav.schedules')) ?></a>
      <a href="#saved-views"><?= $e($t('project.saved_views')) ?></a>
      <a href="#notifications"><?= $e($t('project.notifications')) ?></a>
      <a href="#members"><?= $e($t('project.members')) ?></a>
    </nav>
  </div>

  <?php if ($flash !== null): ?>
    <?= $partial('flash', $flash) ?>
  <?php endif; ?>

  <?php if ($newSecret !== null): ?>
    <div class="token" role="alert">
      <p><strong><?= $e($t('notification.secret_created')) ?></strong></p>
      <div class="token-row"><code class="mono break" dir="ltr"><?= $e($newSecret) ?></code></div>
    </div>
  <?php endif; ?>

  <div class="lead-pair">
    <section class="panel pad" id="scan">
      <div class="panel-h"><h2><?= $e($t('scan.new_title')) ?></h2></div>
      <form method="post" action="<?= $path ?>/scans">
        <?= $csrf ?>
        <fieldset<?= $disabled($canEdit) ?>>
          <?= $canEdit ? '' : $locked('project.scan_locked') ?>
          <div class="f">
            <label for="scan-root-domain"><?= $e($t('project.root_domain')) ?></label>
            <input id="scan-root-domain" class="m" type="text" name="root_domain" value="<?= $e($project['root_domain']) ?>" required dir="ltr"<?= $invalid('scan-root-domain') ?>>
          </div>
          <div class="f">
            <label for="scan-provider"><?= $e($t('scan.provider')) ?></label>
            <select id="scan-provider" name="provider"><option value="moz" selected>Moz</option></select>
          </div>
          <div class="f">
            <label for="scan-urls"><?= $e($t('scan.urls')) ?></label>
            <textarea id="scan-urls" class="m" name="urls" rows="7" required dir="ltr" spellcheck="false" aria-describedby="scan-urls-hint"<?= $invalid('scan-urls') ?>></textarea>
            <p class="hint" id="scan-urls-hint"><?= $e($t('scan.urls_hint')) ?></p>
          </div>
          <div class="actions"><button type="submit" class="btn"<?= $disabled($canEdit) ?>><?= $e($t('scan.submit')) ?></button></div>
        </fieldset>
      </form>
    </section>

    <section class="panel pad" id="scans">
      <div class="panel-h">
        <h2><?= $e($t('dashboard.latest_scans')) ?></h2>
        <?php if ($scans !== []): ?>
          <p class="muted small"><?= $e($t('project.scans_scope')) ?></p>
        <?php endif; ?>
      </div>
      <?php if ($scans === []): ?>
        <div class="empty"><p><?= $e($t('dashboard.no_scans')) ?></p><p class="muted"><?= $e($t('project.no_scans_help')) ?></p></div>
      <?php else: ?>
        <table class="tbl stack">
          <caption class="sr"><?= $e($t('dashboard.latest_scans')) ?></caption>
          <thead>
            <tr>
              <th scope="col" style="width:13%"><?= $e($t('scan.id')) ?></th>
              <th scope="col" style="width:18%"><?= $e($t('scan.status')) ?></th>
              <th scope="col" class="num" style="width:15%"><?= $e($t('scan.total_targets')) ?></th>
              <th scope="col" style="width:28%"><?= $e($t('scan.processed_targets')) ?></th>
              <th scope="col" style="width:26%"><?= $e($t('common.actions')) ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($scans as $scan): ?>
              <tr>
                <td data-label="<?= $e($t('scan.id')) ?>"><strong class="mono">#<?= (int) $scan['id'] ?></strong></td>
                <td data-label="<?= $e($t('scan.status')) ?>"><?= $partial('status_badge', ['status' => $scan['status']]) ?></td>
                <td class="num" data-label="<?= $e($t('scan.total_targets')) ?>"><?= (int) $scan['total_targets'] ?></td>
                <td data-label="<?= $e($t('scan.processed_targets')) ?>"><?= $partial('scan_progress', ['scan' => $scan]) ?></td>
                <td class="act full" data-label="<?= $e($t('common.actions')) ?>"><a href="/scans/<?= (int) $scan['id'] ?>"><?= $e($t('scan.details')) ?><span class="sr"> #<?= (int) $scan['id'] ?></span></a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section>
  </div>

  <div class="duo">
    <section class="panel split" id="schedules">
      <div class="pad">
        <div class="panel-h"><h2><?= $e($t('nav.schedules')) ?></h2></div>
        <?php if ($schedules === []): ?>
          <div class="empty"><p><?= $e($t('schedule.empty')) ?></p><p class="muted"><?= $e($t('schedule.empty_help')) ?></p></div>
        <?php else: ?>
          <table class="tbl stack">
            <caption class="sr"><?= $e($t('nav.schedules')) ?></caption>
            <thead>
              <tr>
                <th scope="col" style="width:28%"><?= $e($t('schedule.name')) ?></th>
                <th scope="col" style="width:38%"><?= $e($t('schedule.rrule')) ?></th>
                <th scope="col" style="width:34%"><?= $e($t('schedule.next_run')) ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($schedules as $schedule): ?>
                <tr>
                  <td class="full" data-label="<?= $e($t('schedule.name')) ?>"><strong class="break"><bdi><?= $e($schedule['name']) ?></bdi></strong></td>
                  <td class="full" data-label="<?= $e($t('schedule.rrule')) ?>"><span class="mono break" dir="ltr"><?= $format->breakable($schedule['rrule']) ?></span></td>
                  <td class="full" data-label="<?= $e($t('schedule.next_run')) ?>"><?= ((int) $schedule['is_active'] === 1 ? $format->time($schedule['next_run_at']) : '') ?: $partial('not_available') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
      <div class="add pad">
        <h3><?= $e($t('schedule.create')) ?></h3>
        <form method="post" action="<?= $path ?>/schedules">
          <?= $csrf ?>
          <fieldset<?= $disabled($canEdit) ?>>
            <?= $canEdit ? '' : $locked('project.schedules_locked') ?>
            <div class="f">
              <label for="schedule-name"><?= $e($t('schedule.name')) ?></label>
              <input id="schedule-name" type="text" name="name" required dir="auto">
            </div>
            <div class="formrow">
              <div class="f">
                <label for="schedule-timezone"><?= $e($t('schedule.timezone')) ?></label>
                <input id="schedule-timezone" type="text" name="timezone" value="UTC" dir="ltr"<?= $invalid('schedule-timezone') ?>>
              </div>
              <div class="f">
                <label for="schedule-root-domain"><?= $e($t('project.root_domain')) ?></label>
                <input id="schedule-root-domain" class="m" type="text" name="root_domain" value="<?= $e($project['root_domain']) ?>" required dir="ltr"<?= $invalid('schedule-root-domain') ?>>
              </div>
            </div>
            <div class="f">
              <label for="schedule-rrule"><?= $e($t('schedule.rrule')) ?></label>
              <input id="schedule-rrule" class="m" type="text" name="rrule" value="FREQ=HOURLY;INTERVAL=24" required dir="ltr" aria-describedby="schedule-rrule-hint"<?= $invalid('schedule-rrule') ?>>
              <p class="hint" id="schedule-rrule-hint"><?= $e($t('schedule.rrule_hint')) ?></p>
            </div>
            <div class="f">
              <label for="schedule-targets"><?= $e($t('scan.urls')) ?></label>
              <textarea id="schedule-targets" class="m" name="targets" rows="4" required dir="ltr" spellcheck="false"<?= $invalid('schedule-targets') ?>></textarea>
            </div>
            <div class="actions"><button type="submit" class="btn"<?= $disabled($canEdit) ?>><?= $e($t('schedule.create')) ?></button></div>
          </fieldset>
        </form>
      </div>
    </section>

    <section class="panel split" id="saved-views">
      <div class="pad">
        <div class="panel-h"><h2><?= $e($t('project.saved_views')) ?></h2></div>
        <?php if ($savedViews === []): ?>
          <div class="empty"><p><?= $e($t('saved_view.empty')) ?></p><p class="muted"><?= $e($t('saved_view.empty_help')) ?></p></div>
        <?php else: ?>
          <table class="tbl stack">
            <caption class="sr"><?= $e($t('project.saved_views')) ?></caption>
            <thead>
              <tr>
                <th scope="col" style="width:34%"><?= $e($t('common.name')) ?></th>
                <th scope="col" style="width:66%"><?= $e($t('saved_view.filters')) ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($savedViews as $view): ?>
                <tr>
                  <td class="full" data-label="<?= $e($t('common.name')) ?>"><strong class="break"><bdi><?= $e($view['name']) ?></bdi></strong></td>
                  <td class="full" data-label="<?= $e($t('saved_view.filters')) ?>">
                    <span class="tags">
                      <?php foreach ($filterTags($view['filters_json']) as $filter): ?>
                        <?php if ($filter['text'] !== null): ?>
                          <span class="tag"><?= $e($t($filter['label']) . ': ' . $t($filter['text'])) ?></span>
                        <?php else: ?>
                          <span class="tag break" style="white-space:normal"><?= $e($t($filter['label'])) ?>: <bdi><?= $e($filter['value']) ?></bdi></span>
                        <?php endif; ?>
                      <?php endforeach; ?>
                    </span>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
      <div class="add pad">
        <h3><?= $e($t('saved_view.add')) ?></h3>
        <form method="post" action="<?= $path ?>/saved-views">
          <?= $csrf ?>
          <fieldset>
            <div class="f">
              <label for="view-name"><?= $e($t('common.name')) ?></label>
              <input id="view-name" type="text" name="name" required dir="auto">
            </div>
            <div class="formrow">
              <div class="f">
                <label for="view-sort"><?= $e($t('scan.sort')) ?></label>
                <select id="view-sort" name="sort">
                  <?php foreach ([ResultFilters::DEFAULT_SORT, 'da_desc'] as $sort): ?>
                    <option value="<?= $e($sort) ?>"><?= $e($t(ResultFilters::SORTS[$sort])) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="f">
                <label for="view-status"><?= $e($t('scan.status')) ?></label>
                <select id="view-status" name="status">
                  <option value=""><?= $e($t('scan.any_status')) ?></option>
                  <?php foreach (ResultFilters::STATUSES as $value => $label): ?>
                    <option value="<?= $e($value) ?>"><?= $e($t($label)) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="f">
                <label for="view-link-type"><?= $e($t('result.link_type')) ?></label>
                <select id="view-link-type" name="link_type">
                  <option value=""><?= $e($t('scan.any_link_type')) ?></option>
                  <?php foreach (ResultFilters::LINK_TYPES as $value => $label): ?>
                    <option value="<?= $e($value) ?>"><?= $e($t($label)) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="f">
                <label for="view-search"><?= $e($t('scan.filter_search')) ?></label>
                <input id="view-search" type="text" name="search" dir="auto">
              </div>
            </div>
            <div class="actions"><button type="submit" class="btn"><?= $e($t('saved_view.save')) ?></button></div>
          </fieldset>
        </form>
      </div>
    </section>
  </div>

  <div class="duo">
    <section class="panel split" id="notifications">
      <div class="pad">
        <div class="panel-h">
          <h2><?= $e($t('project.notifications')) ?></h2>
          <p class="muted small"><?= $e($t('notification.event_scan_completed')) ?></p>
        </div>
        <?php if ($notifications === []): ?>
          <div class="empty"><p><?= $e($t('notification.empty')) ?></p><p class="muted"><?= $e($t('notification.empty_help')) ?></p></div>
        <?php else: ?>
          <table class="tbl stack">
            <caption class="sr"><?= $e($t('project.notifications')) ?></caption>
            <thead>
              <tr>
                <th scope="col" style="width:26%"><?= $e($t('notification.channel')) ?></th>
                <th scope="col" style="width:74%"><?= $e($t('notification.destination')) ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($notifications as $notification): ?>
                <tr>
                  <td class="full" data-label="<?= $e($t('notification.channel')) ?>"><span class="tag"><?= $e($t('channel.' . $notification['channel'])) ?></span></td>
                  <td class="full" data-label="<?= $e($t('notification.destination')) ?>"><span class="mono break" dir="ltr"><?= $format->breakable($canEdit ? $notification['destination'] : ViewFormatter::maskDestination($notification['destination'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
      <div class="add pad">
        <h3><?= $e($t('notification.add')) ?></h3>
        <form method="post" action="<?= $path ?>/notifications">
          <?= $csrf ?>
          <fieldset<?= $disabled($canEdit) ?>>
            <?= $canEdit ? '' : $locked('project.notifications_locked') ?>
            <div class="f">
              <label for="notification-channel"><?= $e($t('notification.channel')) ?></label>
              <select id="notification-channel" name="channel"<?= $invalid('notification-channel') ?>>
                <?php foreach (['email', 'slack', 'webhook'] as $channel): ?>
                  <option value="<?= $channel ?>"><?= $e($t('channel.' . $channel)) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="f">
              <label for="notification-destination"><?= $e($t('notification.destination')) ?></label>
              <input id="notification-destination" class="m" type="text" name="destination" required dir="ltr" aria-describedby="notification-destination-hint">
              <p class="hint" id="notification-destination-hint"><?= $e($t('notification.destination_hint')) ?></p>
            </div>
            <div class="f">
              <label for="notification-secret"><?= $e($t('notification.secret')) ?></label>
              <input id="notification-secret" type="password" name="secret" autocomplete="off" dir="ltr" aria-describedby="notification-secret-hint"<?= $invalid('notification-secret') ?>>
              <p class="hint" id="notification-secret-hint"><?= $e($t('notification.secret_hint')) ?></p>
            </div>
            <div class="actions"><button type="submit" class="btn"<?= $disabled($canEdit) ?>><?= $e($t('notification.add')) ?></button></div>
          </fieldset>
        </form>
      </div>
    </section>

    <section class="panel split" id="members">
      <div class="pad">
        <div class="panel-h"><h2><?= $e($t('project.members')) ?></h2></div>
        <table class="tbl stack">
          <caption class="sr"><?= $e($t('project.members')) ?></caption>
          <thead>
            <tr>
              <th scope="col" style="width:<?= $canManageMembers ? 50 : 70 ?>%"><?= $e($t('auth.email')) ?></th>
              <th scope="col" style="width:<?= $canManageMembers ? 24 : 30 ?>%"><?= $e($t('project.role')) ?></th>
              <?php if ($canManageMembers): ?>
                <th scope="col" style="width:26%"><?= $e($t('common.actions')) ?></th>
              <?php endif; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($members as $member): ?>
              <tr>
                <td class="full" data-label="<?= $e($t('auth.email')) ?>"><span class="mono break" dir="ltr"><?= $format->breakable($member['email']) ?></span></td>
                <td data-label="<?= $e($t('project.role')) ?>"><span class="tag role"><?= $e($t('role.' . $member['role'])) ?></span></td>
                <?php if ($canManageMembers): ?>
                  <td data-label="<?= $e($t('common.actions')) ?>">
                    <form method="post" action="<?= $path ?>/members/remove">
                      <?= $csrf ?>
                      <input type="hidden" name="email" value="<?= $e($member['email']) ?>">
                      <button type="submit" class="btn quiet" aria-label="<?= $e($t('common.delete') . ': ' . $member['email']) ?>"><?= $e($t('common.delete')) ?></button>
                    </form>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="add pad">
        <h3><?= $e($t('project.add_member')) ?></h3>
        <form method="post" action="<?= $path ?>/members">
          <?= $csrf ?>
          <fieldset<?= $disabled($canManageMembers) ?>>
            <?= $canManageMembers ? '' : $locked('project.members_locked') ?>
            <div class="f">
              <label for="member-email"><?= $e($t('auth.email')) ?></label>
              <input id="member-email" type="email" name="email" required dir="ltr" aria-describedby="member-email-hint"<?= $invalid('member-email') ?>>
              <p class="hint" id="member-email-hint"><?= $e($t('project.member_hint')) ?></p>
            </div>
            <div class="f">
              <label for="member-role"><?= $e($t('project.role')) ?></label>
              <select id="member-role" name="role">
                <?php foreach (['viewer', 'editor', 'admin'] as $role): ?>
                  <option value="<?= $role ?>"><?= $e($t('role.' . $role)) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="actions"><button type="submit" class="btn"<?= $disabled($canManageMembers) ?>><?= $e($t('project.save_member')) ?></button></div>
          </fieldset>
        </form>
      </div>
    </section>
  </div>
</main>
<?= $partial('foot') ?>
<?= $partial('form_submit_feedback') ?>
</body>
</html>
