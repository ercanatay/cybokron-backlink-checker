<?php

declare(strict_types=1);

namespace BacklinkChecker\Controllers;

use BacklinkChecker\Database\Database;
use BacklinkChecker\Http\Authz;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Http\Response;
use BacklinkChecker\Security\TokenService;
use BacklinkChecker\Services\AuditService;
use BacklinkChecker\Services\ExportService;
use BacklinkChecker\Services\LoginService;
use BacklinkChecker\Services\ProjectService;
use BacklinkChecker\Services\ScanService;
use BacklinkChecker\Services\ScheduleService;
use BacklinkChecker\Exceptions\ValidationException;
use BacklinkChecker\Services\TokenAuthService;
use BacklinkChecker\Services\WebhookService;
use BacklinkChecker\Support\ViewFormatter;

final class ApiController
{
    public function __construct(
        private readonly LoginService $login,
        private readonly TokenService $tokens,
        private readonly TokenAuthService $tokenAuth,
        private readonly ProjectService $projects,
        private readonly ScanService $scans,
        private readonly ScheduleService $schedules,
        private readonly ExportService $exports,
        private readonly WebhookService $webhooks,
        private readonly Database $db,
        private readonly AuditService $audit
    ) {
    }

    public function login(Request $request): Response
    {
        $input = $request->input();
        $email = $input->string('email');
        $password = $input->string('password');
        $name = $input->string('token_name', 'API Token');
        $scopes = $input->lines('scopes');

        $user = $this->login->attempt($email, $password, $request->ip());
        if ($user === null) {
            return $this->error('auth_failed', 'Invalid credentials', 401);
        }

        try {
            $token = $this->tokens->createToken((int) $user['id'], $name, $scopes);
        } catch (ValidationException $e) {
            return $this->error('validation_error', $e->getMessage(), 422);
        }
        $this->audit->log((int) $user['id'], 'token.create', 'token', (string) $token['id'], ['scopes' => $scopes]);

        return Response::json([
            'token' => $token['plain'],
            'token_id' => $token['id'],
            'expires_at' => $token['expires_at'],
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
                'roles' => $user['roles'],
            ],
        ], 201);
    }

    /**
     * Revokes the token of the request itself, so it needs no scope.
     */
    public function logout(Request $request): Response
    {
        $user = $this->requireTokenUser($request, []);

        return $this->revoke($user, (int) $user['token']['id']);
    }

    public function listTokens(Request $request): Response
    {
        $user = $this->requireTokenUser($request, ['tokens:manage']);

        return Response::json(['tokens' => $this->tokens->listForUser((int) $user['id'])]);
    }

    /**
     * @param array<string, string> $params
     */
    public function revokeToken(Request $request, array $params): Response
    {
        $user = $this->requireTokenUser($request, ['tokens:manage']);

        return $this->revoke($user, (int) ($params['tokenId'] ?? 0));
    }

    /**
     * @param array<string, string> $params
     */
    public function removeProjectMember(Request $request, array $params): Response
    {
        $user = $this->requireTokenUser($request, ['projects:write']);
        $projectId = (int) ($params['projectId'] ?? 0);
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null || !Authz::canManageMembers($project, $user)) {
            return $this->error('forbidden', 'Project access denied', 403);
        }

        try {
            $memberId = $this->projects->removeMember($projectId, $request->input()->string('email'));
        } catch (ValidationException $e) {
            return $this->error('validation_error', $e->getMessage(), 422);
        }
        $this->audit($user, 'project.member.remove', 'project', $projectId, ['member_id' => $memberId]);

        return Response::json(['status' => 'removed']);
    }

    public function createProject(Request $request): Response
    {
        $user = $this->requireTokenUser($request, ['projects:write']);
        if (!Authz::canCreateProjects($user)) {
            return $this->error('forbidden', 'Your role cannot create projects', 403);
        }

        $input = $request->input();
        $name = $input->string('name');
        $rootDomain = $input->string('root_domain');
        $description = $input->string('description');

        try {
            $projectId = $this->projects->create((int) $user['id'], $name, $rootDomain, $description);
            $this->audit($user, 'project.create', 'project', $projectId);

            return Response::json(['project_id' => $projectId], 201);
        } catch (ValidationException $e) {
            return $this->error('validation_error', $e->getMessage(), 422);
        } catch (\Throwable) {
            return $this->error('server_error', 'Unexpected server error', 500);
        }
    }

    public function createScan(Request $request): Response
    {
        $user = $this->requireTokenUser($request, ['scans:write']);
        $input = $request->input();

        $projectId = $input->int('project_id');
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null) {
            return $this->error('forbidden', 'Project access denied', 403);
        }
        if (!Authz::canEditProject($project, $user)) {
            return $this->error('forbidden', 'Your project role is read-only', 403);
        }

        $rootDomain = $input->string('root_domain', (string) $project['root_domain']);
        $urls = $input->lines('urls');
        $provider = $input->string('provider', 'moz');

        try {
            $scanId = $this->scans->createScan($projectId, (int) $user['id'], $rootDomain, $urls, $provider);
            $this->audit($user, 'scan.create', 'scan', $scanId, ['project_id' => $projectId]);

            return Response::json(['scan_id' => $scanId], 202);
        } catch (ValidationException $e) {
            return $this->error('validation_error', $e->getMessage(), 422);
        } catch (\Throwable) {
            return $this->error('server_error', 'Unexpected server error', 500);
        }
    }

    /**
     * @param array<string, string> $params
     */
    public function showScan(Request $request, array $params): Response
    {
        $user = $this->requireTokenUser($request, ['scans:read']);
        $scanId = (int) ($params['scanId'] ?? 0);

        // The same answer for a missing scan and one of another project: ids are counted up, so the difference would tell what exists.
        $scan = $this->scans->findScan($scanId);
        $project = $scan === null ? null : $this->projects->findForUser((int) $scan['project_id'], (int) $user['id']);
        if ($scan === null || $project === null) {
            return $this->error('not_found', 'Scan not found', 404);
        }

        return Response::json(['scan' => $scan]);
    }

    /**
     * @param array<string, string> $params
     */
    public function scanResults(Request $request, array $params): Response
    {
        $user = $this->requireTokenUser($request, ['scans:read']);
        $scanId = (int) ($params['scanId'] ?? 0);

        // The same answer for a missing scan and one of another project: ids are counted up, so the difference would tell what exists.
        $scan = $this->scans->findScan($scanId);
        $project = $scan === null ? null : $this->projects->findForUser((int) $scan['project_id'], (int) $user['id']);
        if ($scan === null || $project === null) {
            return $this->error('not_found', 'Scan not found', 404);
        }

        $query = $request->queryInput();
        $filters = [
            'status' => $query->string('status'),
            'link_type' => $query->string('link_type'),
            'search' => $query->string('search'),
            'sort' => $query->string('sort', 'id_desc'),
        ];

        $results = $this->scans->results($scanId, $filters);

        return Response::json(['scan_id' => $scanId, 'results' => $results]);
    }

    /**
     * @param array<string, string> $params
     */
    public function cancelScan(Request $request, array $params): Response
    {
        $user = $this->requireTokenUser($request, ['scans:write']);
        $scanId = (int) ($params['scanId'] ?? 0);

        // The same answer for a missing scan and one of another project: ids are counted up, so the difference would tell what exists.
        $scan = $this->scans->findScan($scanId);
        $project = $scan === null ? null : $this->projects->findForUser((int) $scan['project_id'], (int) $user['id']);
        if ($scan === null || $project === null) {
            return $this->error('not_found', 'Scan not found', 404);
        }
        if (!Authz::canEditProject($project, $user)) {
            return $this->error('forbidden', 'Your project role is read-only', 403);
        }

        $this->scans->cancelScan($scanId);
        $this->audit($user, 'scan.cancel', 'scan', $scanId);

        return Response::json(['status' => 'cancelled']);
    }

    public function createSchedule(Request $request): Response
    {
        $user = $this->requireTokenUser($request, ['schedules:write']);
        $input = $request->input();

        $projectId = $input->int('project_id');
        $project = $this->projects->findForUser($projectId, (int) $user['id']);
        if ($project === null) {
            return $this->error('forbidden', 'Project access denied', 403);
        }
        if (!Authz::canEditProject($project, $user)) {
            return $this->error('forbidden', 'Your project role is read-only', 403);
        }

        $name = $input->string('name', 'Scheduled Scan');
        $rootDomain = $input->string('root_domain', (string) $project['root_domain']);
        $targets = $input->lines('targets');
        $rrule = $input->string('rrule', 'FREQ=HOURLY;INTERVAL=24');
        $timezone = $input->string('timezone', 'UTC');

        try {
            $scheduleId = $this->schedules->create($projectId, (int) $user['id'], $name, $rootDomain, $targets, $rrule, $timezone);
            $this->audit($user, 'schedule.create', 'schedule', $scheduleId, ['project_id' => $projectId]);

            return Response::json(['schedule_id' => $scheduleId], 201);
        } catch (ValidationException $e) {
            return $this->error('validation_error', $e->getMessage(), 422);
        } catch (\Throwable) {
            return $this->error('server_error', 'Unexpected server error', 500);
        }
    }

    /**
     * @param array<string, string> $params
     */
    public function downloadExport(Request $request, array $params): Response
    {
        $user = $this->requireTokenUser($request, ['exports:read']);
        $exportId = (int) ($params['exportId'] ?? 0);

        $export = $this->db->fetchOne(
            'SELECT e.* FROM exports e JOIN project_members pm ON pm.project_id = e.project_id WHERE e.id = ? AND pm.user_id = ?',
            [$exportId, $user['id']]
        );
        $filePath = (string) ($export['file_path'] ?? '');
        if ($export === null || $filePath === '' || !is_file($filePath) || !$this->exports->isValidExportPath($filePath)) {
            return $this->error('not_found', 'Export not found', 404);
        }

        $mime = match ((string) $export['format']) {
            'json' => 'application/json; charset=utf-8',
            'txt' => 'text/plain; charset=utf-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'text/csv; charset=utf-8',
        };

        $this->audit($user, 'export.download', 'export', $exportId, ['scan_id' => (int) $export['scan_id']]);

        return new Response(200, (string) file_get_contents($filePath), [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="' . basename($filePath) . '"',
        ]);
    }

    public function testWebhook(Request $request): Response
    {
        $user = $this->requireTokenUser($request, ['webhooks:test']);
        $input = $request->input();

        // The server sends a request for the caller, which is a write like a scan. Without a project, one that can be edited is enough.
        $projectId = $input->int('project_id');
        $isEditor = static fn (?array $project): bool => $project !== null && Authz::canEditProject($project, $user);
        $isAllowed = $input->has('project_id')
            ? $isEditor($this->projects->findForUser($projectId, (int) $user['id']))
            : Authz::isAdmin($user) || array_filter($this->projects->listForUser((int) $user['id']), $isEditor) !== [];
        if (!$isAllowed) {
            return $this->error('forbidden', 'Your project role is read-only', 403);
        }

        $notification = [
            'id' => 0,
            'destination' => $input->string('url'),
            'secret' => $input->string('secret'),
        ];

        if ($notification['destination'] === '') {
            return $this->error('validation_error', 'url is required', 422);
        }

        $result = $this->webhooks->deliver($notification, [
            'event' => 'webhook.test',
            'timestamp' => gmdate('c'),
            'scan' => ['id' => 0, 'project_id' => $projectId, 'status' => 'test'],
        ]);

        $this->audit($user, 'webhook.test', 'webhook', null, [
            'destination' => ViewFormatter::maskDestination($notification['destination']),
            'status_code' => $result['status_code'],
        ] + ($projectId > 0 ? ['project_id' => $projectId] : []));

        // The answer of the target stays on the server; it could come from a service the caller cannot reach.
        return Response::json(
            ['success' => $result['success'], 'status_code' => $result['status_code']],
            $result['success'] ? 200 : 502
        );
    }

    /**
     * @param array<int, string> $scopes
     * @return array<string, mixed>
     */
    private function requireTokenUser(Request $request, array $scopes): array
    {
        $user = $this->tokenAuth->authenticateBearer($request->header('Authorization'), $scopes);
        if ($user === null) {
            throw new \RuntimeException('Unauthorized');
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $user Owner of the token that was used for the request
     */
    private function revoke(array $user, int $tokenId): Response
    {
        if (!$this->tokens->revoke($tokenId, (int) $user['id'])) {
            return $this->error('not_found', 'Token not found', 404);
        }
        $this->audit($user, 'token.revoke', 'token', $tokenId);

        return Response::json(['status' => 'revoked']);
    }

    /**
     * @param array<string, mixed> $user Owner of the token that was used for the request
     * @param array<string, mixed> $metadata
     */
    private function audit(array $user, string $action, string $targetType, ?int $targetId, array $metadata = []): void
    {
        $this->audit->log((int) $user['id'], $action, $targetType, $targetId === null ? null : (string) $targetId, $metadata + ['token_id' => (int) $user['token']['id']]);
    }

    private function error(string $code, string $message, int $status): Response
    {
        return Response::json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }
}
