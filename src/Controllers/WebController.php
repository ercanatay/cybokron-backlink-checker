<?php

declare(strict_types=1);

namespace BacklinkChecker\Controllers;

use BacklinkChecker\Database\Database;
use BacklinkChecker\Exceptions\CsrfException;
use BacklinkChecker\Exceptions\ValidationException;
use BacklinkChecker\Http\Authz;
use BacklinkChecker\Http\RateLimiter;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Http\Response;
use BacklinkChecker\Http\SessionManager;
use BacklinkChecker\I18n\Translator;
use BacklinkChecker\Security\Csrf;
use BacklinkChecker\Security\TokenService;
use BacklinkChecker\Services\AuditService;
use BacklinkChecker\Services\AuthService;
use BacklinkChecker\Services\ExportService;
use BacklinkChecker\Services\LoginService;
use BacklinkChecker\Services\ProjectService;
use BacklinkChecker\Services\RetentionService;
use BacklinkChecker\Services\SavedViewService;
use BacklinkChecker\Services\ScanService;
use BacklinkChecker\Services\ScheduleService;
use BacklinkChecker\Services\SettingsService;
use BacklinkChecker\Services\UpdaterService;
use BacklinkChecker\Support\ResultFilters;
use BacklinkChecker\Support\ViewFormatter;
use BacklinkChecker\Support\ViewRenderer;

final class WebController
{
    /** Members that one user may add per hour. More would be a search for accounts. */
    private const MEMBER_LIMIT = 30;

    public function __construct(
        private readonly Database $db,
        private readonly SessionManager $session,
        private readonly AuthService $auth,
        private readonly LoginService $login,
        private readonly ProjectService $projects,
        private readonly ScanService $scans,
        private readonly ExportService $exports,
        private readonly SavedViewService $savedViews,
        private readonly ScheduleService $schedules,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
        private readonly TokenService $tokens,
        private readonly Csrf $csrf,
        private readonly Translator $translator,
        private readonly ViewRenderer $views,
        private readonly UpdaterService $updater,
        private readonly RetentionService $retention,
        private readonly RateLimiter $rateLimiter
    ) {
    }

    public function home(Request $request): Response
    {
        if ($this->session->user() === null) {
            return Response::redirect('/login');
        }

        return Response::redirect('/dashboard');
    }

    public function login(Request $request): Response
    {
        if ($request->method() === 'GET') {
            return Response::html($this->render('login', ['error' => null]));
        }

        $this->requireCsrf($request);
        $input = $request->input();

        $email = trim($input->string('email'));
        $password = $input->string('password');

        $user = $this->login->attempt($email, $password, $request->ip());
        if ($user === null) {
            return Response::html($this->render('login', ['error' => $this->t('auth.failed')]), 401);
        }

        $this->session->login($user);
        $this->audit->log((int) $user['id'], 'auth.login', 'user', (string) $user['id']);

        return Response::redirect('/dashboard');
    }

    public function logout(Request $request): Response
    {
        $this->requireCsrf($request);

        $user = $this->session->user();
        if ($user !== null) {
            $this->audit->log((int) $user['id'], 'auth.logout', 'user', (string) $user['id']);
        }

        $this->session->logout();

        return Response::redirect('/login');
    }

    public function dashboard(Request $request): Response
    {
        return Response::html($this->renderDashboard($this->requireUser()));
    }

    public function createProject(Request $request): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        if (!Authz::canCreateProjects($user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        $input = $request->input();

        try {
            $projectId = $this->projects->create(
                (int) $user['id'],
                $input->string('name'),
                $input->string('root_domain'),
                $input->string('description')
            );
            $this->audit->log((int) $user['id'], 'project.create', 'project', (string) $projectId);
            $this->flash('success', $this->t('flash.project_created'));
            return Response::redirect('/projects/' . $projectId);
        } catch (ValidationException $e) {
            return Response::html($this->renderDashboard($user, $request->post, $e), 422);
        }
    }

    /**
     * @param array<string, string> $params
     */
    public function showProject(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $projectId = (int) ($params['id'] ?? 0);
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null) {
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        $scans = $this->scans->listScansByProject($projectId);
        $members = $this->projects->members($projectId);
        $notifications = $this->projects->notifications($projectId);
        $savedViews = $this->savedViews->listForUser((int) $user['id'], $projectId);
        $schedules = $this->schedules->listByProject($projectId);
        $flash = $this->pullFlash();

        $newSecret = $_SESSION['new_webhook_secret'] ?? null;
        unset($_SESSION['new_webhook_secret']);

        // The forms only explain these rules; every POST action checks them again.
        return Response::html($this->render('project', [
            'newSecret' => $newSecret,
            'project' => $project,
            'scans' => $scans,
            'members' => $members,
            'notifications' => $notifications,
            'savedViews' => $savedViews,
            'schedules' => $schedules,
            'canEdit' => Authz::canEditProject($project, $user),
            'canManageMembers' => Authz::canManageMembers($project, $user),
            'flash' => $flash,
            'errorField' => match ($flash['key'] ?? null) {
                'validation.root_domain' => 'scan-root-domain',
                'validation.urls_required', 'validation.urls_limit' => 'scan-urls',
                'schedule:validation.root_domain' => 'schedule-root-domain',
                'schedule:validation.urls_required', 'schedule:validation.urls_limit' => 'schedule-targets',
                'schedule:validation.rrule' => 'schedule-rrule',
                'schedule:validation.timezone' => 'schedule-timezone',
                'validation.channel' => 'notification-channel',
                'validation.secret' => 'notification-secret',
                default => null,
            },
        ]));
    }

    /**
     * @param array<string, string> $params
     */
    public function addProjectMember(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        $input = $request->input();

        $projectId = (int) ($params['id'] ?? 0);
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null) {
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        if (!Authz::canManageMembers($project, $user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        $userId = (int) $user['id'];
        $logLimit = fn () => $this->audit->log($userId, 'rate_limit.exceeded', 'project', (string) $projectId, ['limit' => 'members']);
        if (!$this->rateLimiter->hit('members:' . $userId, self::MEMBER_LIMIT, 3600, $logLimit)) {
            $this->flash('error', $this->t('errors.too_many_requests'));

            return Response::redirect('/projects/' . $projectId);
        }

        try {
            $change = $this->projects->addOrUpdateMember($projectId, $input->string('email'), $input->string('role', 'viewer'));
            $this->audit->log($userId, 'project.member.upsert', 'project', (string) $projectId, $change ?? ['member_id' => null]);
            // The same message without an account: the form must not tell which addresses have one.
            $this->flash('success', $this->t('flash.member_saved'));
        } catch (ValidationException $e) {
            $this->flashValidation($e);
        }

        return Response::redirect('/projects/' . $projectId);
    }

    /**
     * @param array<string, string> $params
     */
    public function removeProjectMember(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);

        $projectId = (int) ($params['id'] ?? 0);
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null) {
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        if (!Authz::canManageMembers($project, $user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        try {
            $memberId = $this->projects->removeMember($projectId, $request->input()->string('email'));
            $this->audit->log((int) $user['id'], 'project.member.remove', 'project', (string) $projectId, ['member_id' => $memberId]);
            $this->flash('success', $this->t('flash.member_updated'));
        } catch (ValidationException $e) {
            $this->flash('error', $this->validationMessage($e));
        }

        // An admin who left the project cannot open its page any more.
        return Response::redirect($this->projects->findForUser($projectId, (int) $user['id']) === null ? '/dashboard' : '/projects/' . $projectId);
    }

    /**
     * @param array<string, string> $params
     */
    public function addProjectNotification(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        $input = $request->input();

        $projectId = (int) ($params['id'] ?? 0);
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null) {
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        if (!Authz::canEditProject($project, $user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        try {
            $notification = $this->projects->addNotification(
                $projectId,
                (int) $user['id'],
                $input->string('channel'),
                $input->string('destination'),
                $input->string('secret')
            );
            $this->audit->log((int) $user['id'], 'notification.create', 'notification', (string) $notification['id'], [
                'project_id' => $projectId,
                'channel' => strtolower(trim($input->string('channel'))),
                // Without the path, which works like a password.
                'destination' => ViewFormatter::maskDestination($input->string('destination')),
            ]);
            $this->flash('success', $this->t('flash.notification_added'));
            // The project page shows it once; nobody can read it again later.
            $_SESSION['new_webhook_secret'] = $notification['new_secret'];
        } catch (ValidationException $e) {
            $this->flashValidation($e);
        }

        return Response::redirect('/projects/' . $projectId);
    }

    /**
     * @param array<string, string> $params
     */
    public function createScan(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        $input = $request->input();

        $projectId = (int) ($params['id'] ?? 0);
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null) {
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        if (!Authz::canEditProject($project, $user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        $urls = $input->lines('urls');

        try {
            $scanId = $this->scans->createScan(
                $projectId,
                (int) $user['id'],
                $input->string('root_domain', (string) $project['root_domain']),
                $urls,
                $input->string('provider', 'moz')
            );
            $this->audit->log((int) $user['id'], 'scan.create', 'scan', (string) $scanId, ['project_id' => $projectId]);
            $this->flash('success', $this->t('flash.scan_queued'));
        } catch (ValidationException $e) {
            $this->flashValidation($e);
        }

        return Response::redirect('/projects/' . $projectId);
    }

    /**
     * @param array<string, string> $params
     */
    public function showScan(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $scanId = (int) ($params['id'] ?? 0);
        $scan = $this->scans->findScan($scanId);
        $project = $scan === null ? null : $this->projects->findForUser((int) $scan['project_id'], (int) $user['id']);
        if ($scan === null || $project === null) {
            // The same page for a scan of another project: ids are counted up, so the difference would tell what exists.
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        // Blank text and "0" do not filter the results, so the page must not show them as filters in use.
        $filter = static fn (string $name): string => is_string($request->query[$name] ?? null) ? (trim($request->query[$name]) ?: '') : '';
        $filters = [
            'status' => $filter('status'),
            'link_type' => $filter('link_type'),
            'search' => $filter('search'),
            'sort' => $filter('sort') ?: ResultFilters::DEFAULT_SORT,
        ];

        $results = $this->scans->results($scanId, $filters);
        $trend = $this->scans->trendAgainstPrevious($scanId);

        return Response::html($this->render('scan', [
            'project' => $project,
            'scan' => $scan,
            'canEdit' => Authz::canEditProject($project, $user),
            'results' => $results,
            'trend' => $trend,
            'filters' => $filters,
            'flash' => $this->pullFlash(),
        ]));
    }

    /**
     * @param array<string, string> $params
     */
    public function cancelScan(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);

        $scanId = (int) ($params['id'] ?? 0);
        $scan = $this->scans->findScan($scanId);
        $project = $scan === null ? null : $this->projects->findForUser((int) $scan['project_id'], (int) $user['id']);
        if ($scan === null || $project === null) {
            // The same page for a scan of another project: ids are counted up, so the difference would tell what exists.
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        if (!Authz::canEditProject($project, $user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        $this->scans->cancelScan($scanId);
        $this->audit->log((int) $user['id'], 'scan.cancel', 'scan', (string) $scanId);
        $this->flash('success', $this->t('scan.cancelled'));

        return Response::redirect('/scans/' . $scanId);
    }

    /**
     * @param array<string, string> $params
     */
    public function exportScan(Request $request, array $params): Response
    {
        $user = $this->requireUser();

        $scanId = (int) ($params['scanId'] ?? 0);
        $format = strtolower($request->queryInput()->string('format', 'csv'));

        $scan = $this->scans->findScan($scanId);
        $project = $scan === null ? null : $this->projects->findForUser((int) $scan['project_id'], (int) $user['id']);
        if ($scan === null || $project === null) {
            // The same page for a scan of another project: ids are counted up, so the difference would tell what exists.
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        try {
            $exportId = $this->exports->requestExport((int) $scan['id'], (int) $project['id'], (int) $user['id'], $format);
            $this->audit->log((int) $user['id'], 'export.create', 'export', (string) $exportId, ['scan_id' => $scanId, 'format' => $format]);
        } catch (ValidationException) {
            return Response::html($this->renderError(422, $this->t('errors.invalid_input'), $this->t('errors.title_500')), 422);
        }

        return Response::redirect('/exports/' . $exportId);
    }

    /**
     * @param array<string, string> $params
     */
    public function downloadExport(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $exportId = (int) ($params['id'] ?? 0);

        $export = $this->findAccessibleExport($exportId, (int) $user['id']);

        $filePath = (string) ($export['file_path'] ?? '');
        if ($export === null || $filePath === '' || !is_file($filePath) || !$this->exports->isValidExportPath($filePath)) {
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        $mime = match ((string) $export['format']) {
            'json' => 'application/json; charset=utf-8',
            'txt' => 'text/plain; charset=utf-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'text/csv; charset=utf-8',
        };

        $this->audit->log((int) $user['id'], 'export.download', 'export', (string) $exportId, ['scan_id' => (int) $export['scan_id']]);
        $filename = basename($filePath);

        return new Response(
            200,
            (string) file_get_contents($filePath),
            [
                'Content-Type' => $mime,
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]
        );
    }

    /**
     * @param array<string, string> $params
     */
    public function saveView(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        $input = $request->input();

        $projectId = (int) ($params['id'] ?? 0);
        if ($this->projects->findForUser($projectId, (int) $user['id']) === null) {
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        $this->savedViews->save(
            (int) $user['id'],
            $projectId,
            $input->string('name', 'Default View'),
            [
                'status' => $input->string('status'),
                'link_type' => $input->string('link_type'),
                'search' => $input->string('search'),
                'sort' => $input->string('sort', 'id_desc'),
            ]
        );

        $this->flash('success', $this->t('flash.saved_view_added'));
        return Response::redirect('/projects/' . $projectId);
    }

    /**
     * @param array<string, string> $params
     */
    public function createSchedule(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        $input = $request->input();

        $projectId = (int) ($params['id'] ?? 0);
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null) {
            return Response::html($this->renderError(404, $this->t('errors.not_found')), 404);
        }

        if (!Authz::canEditProject($project, $user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        $targets = $input->lines('targets');

        try {
            $scheduleId = $this->schedules->create(
                $projectId,
                (int) $user['id'],
                $input->string('name', 'Scheduled Scan'),
                $input->string('root_domain', (string) $project['root_domain']),
                $targets,
                $input->string('rrule', 'FREQ=HOURLY;INTERVAL=24'),
                $input->string('timezone', 'UTC')
            );
            $this->audit->log((int) $user['id'], 'schedule.create', 'schedule', (string) $scheduleId, ['project_id' => $projectId]);
            $this->flash('success', $this->t('flash.schedule_created'));
        } catch (ValidationException $e) {
            $this->flashValidation($e, 'schedule');
        }

        return Response::redirect('/projects/' . $projectId);
    }

    public function createApiToken(Request $request): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        $input = $request->input();

        $name = trim($input->string('name', 'Default Token'));
        $scopesRaw = trim($input->string('scopes', 'scans:read'));
        $scopes = array_values(array_filter(array_map('trim', explode(',', $scopesRaw))));

        try {
            $token = $this->tokens->createToken((int) $user['id'], $name, $scopes);
        } catch (ValidationException $e) {
            $this->flash('error', $this->validationMessage($e));
            return Response::redirect('/dashboard');
        }
        $this->audit->log((int) $user['id'], 'token.create', 'token', (string) $token['id'], ['scopes' => $scopes]);

        // The dashboard shows it once, together with the success message.
        $_SESSION['new_token'] = $token['plain'];

        return Response::redirect('/dashboard');
    }

    public function saveSettings(Request $request): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        $input = $request->input();

        // Locale is per-user; telemetry and retention are global (admin-only)
        $locale = $input->string('locale', 'en-US');
        $telemetryEnabled = isset($request->post['telemetry']) && $request->post['telemetry'] === '1';
        $retentionDays = $input->string('retention_days', (string) $this->retention->days());

        if (in_array($locale, $this->translator->supported(), true)) {
            $this->auth->updateLocale((int) $user['id'], $locale);
            $_SESSION['user']['locale'] = $locale;
        }

        if (Authz::isAdmin($user)) {
            // The cleanup deletes data by this number, so an empty or wrong field must not turn into "1 day".
            $days = filter_var(trim($retentionDays), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
            if ($days === false) {
                $this->flash('error', $this->t('settings.retention_days') . ': ' . $this->t('settings.retention_hint'));

                return Response::redirect('/dashboard');
            }

            $values = fn (): array => ['telemetry' => (bool) ($this->settings->get('telemetry.enabled')['enabled'] ?? false), 'retention_days' => $this->retention->days()];
            $before = $values();
            $this->settings->set('telemetry.enabled', ['enabled' => $telemetryEnabled]);
            $this->retention->setDays($days);
            if ($values() !== $before) {
                $this->audit->log((int) $user['id'], 'settings.update', 'settings', null, ['before' => $before, 'after' => $values()]);
            }
        }

        $this->flash('success', $this->t('settings.saved'));

        return Response::redirect('/dashboard');
    }

    public function postUpdaterCheck(Request $request): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        if (!Authz::isAdmin($user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        $jobId = $this->updater->enqueueCheck('web');
        if ($jobId === null) {
            $this->flash('error', $this->t('updater.job_pending'));
            return Response::redirect('/dashboard');
        }

        $this->audit->log((int) $user['id'], 'updater.check.requested', 'updater', (string) $jobId);
        $this->flash('success', $this->t('updater.check_enqueued'));

        return Response::redirect('/dashboard');
    }

    public function postUpdaterApply(Request $request): Response
    {
        $user = $this->requireUser();
        $this->requireCsrf($request);
        if (!Authz::isAdmin($user)) {
            return Response::html($this->renderError(403, $this->t('errors.forbidden')), 403);
        }

        $jobId = $this->updater->enqueueApply('web', $request->input()->string('commit'));
        if ($jobId === null) {
            $this->flash('error', $this->t('updater.job_pending'));
            return Response::redirect('/dashboard');
        }

        $this->audit->log((int) $user['id'], 'updater.apply.requested', 'updater', (string) $jobId, ['commit' => $request->input()->string('commit')]);
        $this->flash('success', $this->t('updater.apply_enqueued'));

        return Response::redirect('/dashboard');
    }

    /**
     * Error card. The title follows the status unless $title is given; $reference is the correlation id for support.
     */
    public function renderError(int $status, string $message, ?string $title = null, ?string $reference = null): string
    {
        return $this->render('error', [
            'status' => $status,
            'title' => $title ?? $this->t('errors.title_' . $status),
            'message' => $message,
            'reference' => $reference,
        ]);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $projectForm Submitted project fields, kept in the form when $error is set
     */
    private function renderDashboard(array $user, array $projectForm = [], ?ValidationException $error = null): string
    {
        $isAdmin = Authz::isAdmin($user);
        $projects = $this->projects->listForUser((int) $user['id']);
        $telemetry = $this->settings->get('telemetry.enabled', ['enabled' => false]);

        $page = $this->render('dashboard', [
            'projects' => $projects,
            'latestScans' => $projects === [] ? [] : $this->scans->listScansByProject((int) $projects[0]['id'], 10),
            'flash' => $this->pullFlash(),
            'newToken' => $_SESSION['new_token'] ?? null,
            'error' => $error === null ? null : $this->validationMessage($error),
            'errorField' => match ($error?->details()['message_key'] ?? null) {
                'validation.project_name_required' => 'name',
                'validation.root_domain' => 'root_domain',
                default => null,
            },
            'projectForm' => [
                'name' => (string) ($projectForm['name'] ?? ''),
                'root_domain' => (string) ($projectForm['root_domain'] ?? ''),
                'description' => (string) ($projectForm['description'] ?? ''),
            ],
            'settingsForm' => [
                'telemetry_enabled' => (bool) ($telemetry['enabled'] ?? false),
                'retention_days' => $this->retention->days(),
            ],
            'isAdmin' => $isAdmin,
            'canCreateProjects' => Authz::canCreateProjects($user),
            'updater' => $isAdmin ? ['config' => $this->updater->config(), 'state' => $this->updater->state()] : null,
        ]);
        unset($_SESSION['new_token']);

        return $page;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $view, array $data = []): string
    {
        $user = $this->session->user();
        $locale = $this->session->locale();
        $isRtl = $this->translator->isRtl($locale);

        return $this->views->render($view, array_merge($data, [
            't' => fn(string $key, array $params = []): string => $this->translator->trans($key, $params, $locale),
            'e' => ViewFormatter::escape(...),
            'format' => new ViewFormatter($locale),
            'partial' => fn(string $name, array $params = []): string => $this->render('partials/' . $name, $params),
            'csrfToken' => $this->csrf->token(),
            'user' => $user,
            'locale' => $locale,
            'supportedLocales' => $this->translator->supported(),
            'isRtl' => $isRtl,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function requireUser(): array
    {
        $user = $this->session->user();
        if ($user === null) {
            throw new \RuntimeException('Authentication required');
        }

        return $user;
    }

    private function requireCsrf(Request $request): void
    {
        $token = $request->post['_csrf'] ?? null;
        if (!is_string($token) || !$this->csrf->validate($token)) {
            throw new CsrfException();
        }
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION['_flash'] = ['type' => $type, 'message' => $message];
        unset($_SESSION['_flash_key']);
    }

    /**
     * Error message for the next page, with the key that tells it which field to mark.
     *
     * @param string|null $form Needed when another form on the page has a field with the same rule
     */
    private function flashValidation(ValidationException $e, ?string $form = null): void
    {
        $this->flash('error', $this->validationMessage($e));
        $key = $e->details()['message_key'] ?? null;
        $_SESSION['_flash_key'] = $form === null || $key === null ? $key : $form . ':' . $key;
    }

    /**
     * @return array{type: string, message: string, key: string|null}|null key is set for validation errors
     */
    private function pullFlash(): ?array
    {
        $flash = $_SESSION['_flash'] ?? null;
        $key = $_SESSION['_flash_key'] ?? null;
        unset($_SESSION['_flash'], $_SESSION['_flash_key']);

        if (!is_array($flash)) {
            return null;
        }

        return [
            'type' => (string) ($flash['type'] ?? 'info'),
            'message' => (string) ($flash['message'] ?? ''),
            'key' => is_string($key) ? $key : null,
        ];
    }

    private function t(string $key, array $params = []): string
    {
        return $this->translator->trans($key, $params, $this->session->locale());
    }

    private function validationMessage(ValidationException $e): string
    {
        $key = $e->details()['message_key'] ?? null;

        return is_string($key) ? $this->t($key) : $e->getMessage();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findAccessibleExport(int $exportId, int $userId): ?array
    {
        $export = $this->db->fetchOne(
            'SELECT e.* FROM exports e JOIN project_members pm ON pm.project_id = e.project_id WHERE e.id = ? AND pm.user_id = ?',
            [$exportId, $userId]
        );

        return $export;
    }
}
