<?php

declare(strict_types=1);

namespace BacklinkChecker;

use BacklinkChecker\Config\Config;
use BacklinkChecker\Config\EnvLoader;
use BacklinkChecker\Controllers\ApiController;
use BacklinkChecker\Controllers\WebController;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Database\Migrator;
use BacklinkChecker\Domain\Url\LinkClassifier;
use BacklinkChecker\Domain\Url\UrlNormalizer;
use BacklinkChecker\Exceptions\CsrfException;
use BacklinkChecker\Exceptions\InvalidInputException;
use BacklinkChecker\Exceptions\LoginLimitException;
use BacklinkChecker\Http\RateLimiter;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Http\Responder;
use BacklinkChecker\Http\Response;
use BacklinkChecker\Http\Router;
use BacklinkChecker\Http\SecurityHeaders;
use BacklinkChecker\Http\SessionManager;
use BacklinkChecker\Http\TrustedProxies;
use BacklinkChecker\I18n\LocaleDetector;
use BacklinkChecker\I18n\Translator;
use BacklinkChecker\Logging\JsonLogger;
use BacklinkChecker\Providers\MozMetricsProvider;
use BacklinkChecker\Security\Csrf;
use BacklinkChecker\Security\PasswordHasher;
use BacklinkChecker\Security\TokenService;
use BacklinkChecker\Services\AuditService;
use BacklinkChecker\Services\AuthService;
use BacklinkChecker\Services\BacklinkAnalyzerService;
use BacklinkChecker\Services\ExportService;
use BacklinkChecker\Services\HttpClient;
use BacklinkChecker\Services\LoginService;
use BacklinkChecker\Services\NotificationService;
use BacklinkChecker\Services\ProjectService;
use BacklinkChecker\Services\ProviderCacheService;
use BacklinkChecker\Services\QueueService;
use BacklinkChecker\Services\RetentionService;
use BacklinkChecker\Services\SavedViewService;
use BacklinkChecker\Services\ScanService;
use BacklinkChecker\Services\ScheduleService;
use BacklinkChecker\Services\SettingsService;
use BacklinkChecker\Services\TelemetryService;
use BacklinkChecker\Services\TokenAuthService;
use BacklinkChecker\Services\UpdaterService;
use BacklinkChecker\Services\WebhookService;
use BacklinkChecker\Support\PrivateFiles;
use BacklinkChecker\Support\Uuid;
use BacklinkChecker\Support\ViewFormatter;
use BacklinkChecker\Support\ViewRenderer;

final class App
{
    private Config $config;
    private Database $db;
    private JsonLogger $logger;
    private TrustedProxies $proxies;
    private SessionManager $session;
    private Router $router;
    private Responder $responder;
    private RateLimiter $rateLimiter;
    private AuthService $auth;
    private AuditService $audit;
    private WebController $web;
    private ApiController $api;
    private ProjectService $projectService;
    private ScanService $scanService;
    private QueueService $queue;
    private ScheduleService $scheduleService;
    private WebhookService $webhookService;
    private RetentionService $retentionService;
    private UpdaterService $updaterService;
    private TokenService $tokenService;
    private Translator $translator;

    public function __construct(private readonly string $rootPath)
    {
        EnvLoader::load($this->rootPath);
        $this->config = Config::build($this->rootPath);
        date_default_timezone_set($this->config->string('APP_TIMEZONE', 'UTC'));

        $this->restrictDataFolders();
        $this->logger = new JsonLogger($this->config->string('LOG_ABSOLUTE_PATH'));
        $this->db = new Database($this->config->string('DB_ABSOLUTE_PATH'));

        $migrator = new Migrator($this->db, $this->rootPath . '/migrations', $this->logger);
        $migrator->migrate();

        $this->session = new SessionManager($this->config);
        $this->proxies = new TrustedProxies($this->config);
        $this->session->start(Request::isHttps($this->proxies->apply($_SERVER)));
        $this->rateLimiter = new RateLimiter($this->db);

        $passwordHasher = new PasswordHasher();
        $csrf = new Csrf();
        $auth = new AuthService($this->db, $passwordHasher, $this->config, $this->logger);
        $auth->bootstrapDefaults();
        $this->auth = $auth;

        $normalizer = new UrlNormalizer();
        $http = new HttpClient($this->config);
        $providerCache = new ProviderCacheService($this->db);
        $mozProvider = new MozMetricsProvider($this->config, $http, $providerCache);

        $queue = new QueueService($this->db, $this->config);
        $settings = new SettingsService($this->db);
        $telemetry = new TelemetryService($this->config, $this->db);
        $audit = new AuditService($this->db);
        $login = new LoginService($this->db, $this->config, $auth, $audit, $this->rateLimiter);
        $updater = new UpdaterService($this->config, $this->db, $settings, $queue, $this->logger, $this->rootPath);

        $projectService = new ProjectService($this->db, $normalizer);
        $savedViews = new SavedViewService($this->db);
        $scheduleService = new ScheduleService($this->db);
        $notificationService = new NotificationService($this->db, $this->config, $http, $queue);

        $analyzer = new BacklinkAnalyzerService($http, $normalizer, new LinkClassifier());

        $scanService = new ScanService(
            $this->db,
            $this->config,
            $normalizer,
            $queue,
            $analyzer,
            $mozProvider,
            $notificationService,
            $telemetry
        );

        $exports = new ExportService($this->db, $this->config);
        $retention = new RetentionService($this->db, $this->config, $settings, $exports);
        $tokenService = new TokenService($this->db, $this->config->int('API_TOKEN_TTL_DAYS', 90));
        $this->tokenService = $tokenService;
        $tokenAuth = new TokenAuthService($tokenService, $auth);

        $webhookService = new WebhookService($http, $this->db, $this->config);

        $localeDetector = new LocaleDetector();
        $supportedLocales = [
            'en-US', 'tr-TR', 'es-ES', 'fr-FR', 'de-DE', 'it-IT', 'pt-BR', 'nl-NL', 'ru-RU', 'ar-SA',
        ];

        $detectedLocale = $localeDetector->detect(
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null,
            $supportedLocales,
            $this->config->string('APP_DEFAULT_LOCALE', 'en-US')
        );

        if (empty($_SESSION['guest_locale'])) {
            $_SESSION['guest_locale'] = $detectedLocale;
        }

        $translator = new Translator(
            $this->rootPath . '/resources/lang',
            $supportedLocales,
            $this->config->string('APP_FALLBACK_LOCALE', 'en-US')
        );

        $viewRenderer = new ViewRenderer($this->rootPath . '/templates');

        $this->web = new WebController(
            $this->db,
            $this->session,
            $auth,
            $login,
            $projectService,
            $scanService,
            $exports,
            $savedViews,
            $scheduleService,
            $settings,
            $audit,
            $tokenService,
            $csrf,
            $translator,
            $viewRenderer,
            $updater,
            $retention,
            $this->rateLimiter
        );

        $this->api = new ApiController(
            $login,
            $tokenService,
            $tokenAuth,
            $projectService,
            $scanService,
            $scheduleService,
            $exports,
            $webhookService,
            $this->db,
            $audit
        );

        $this->router = new Router();
        $this->registerRoutes();

        $this->responder = new Responder();

        $this->audit = $audit;
        $this->projectService = $projectService;
        $this->scanService = $scanService;
        $this->queue = $queue;
        $this->scheduleService = $scheduleService;
        $this->webhookService = $webhookService;
        $this->retentionService = $retention;
        $this->updaterService = $updater;
        $this->translator = $translator;
    }

    public function run(?Request $request = null): void
    {
        $request = $request ?? Request::fromGlobals();
        $request = $request->withServer($this->proxies->apply($request->server));
        // HEAD asks for the headers of the same GET request, so everything below handles it as one.
        $isHead = $request->method() === 'HEAD';
        if ($isHead) {
            $request = $request->withServer(['REQUEST_METHOD' => 'GET'] + $request->server);
        }
        $session = $_SESSION ?? [];
        $correlationId = (string) $request->header('X-Correlation-Id');
        // The id ends up in logs, headers and pages, so a caller may only choose a plain one.
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $correlationId) !== 1) {
            $correlationId = Uuid::v4();
        }
        $this->audit->setRequest($request, $correlationId);

        // Buffered output cannot send the headers early, and headers set first survive a fatal error in a handler.
        ob_start();
        try {
            SecurityHeaders::send($this->transportHeaders($request) + ['X-Correlation-Id' => $correlationId]);
            $this->handle($request, $correlationId);
        } finally {
            if ($isHead) {
                ob_clean();
                // Nobody sees the page, so messages, new tokens and new secrets wait for the next one.
                $_SESSION = $session;
            }
            ob_end_flush();
        }
    }

    private function handle(Request $request, string $correlationId): void
    {
        $allowedHosts = $this->allowedHosts();
        if ($allowedHosts !== [] && !in_array($request->hostName(), $allowedHosts, true)) {
            $this->logger->warning('host_rejected', ['host' => $request->host(), 'correlation_id' => $correlationId]);
            $this->responder->emit(Response::html('<h1>400 Bad Request</h1>', 400), $this->securityHeaders($correlationId));
            return;
        }

        if ($this->config->bool('SECURITY_FORCE_HTTPS', false) && !$request->isSecure() && php_sapi_name() !== 'cli-server') {
            $this->responder->emit(Response::redirect('https://' . $this->httpsAuthority($request) . $request->path(), 301), $this->securityHeaders($correlationId));
            return;
        }

        try {
            $this->session->refresh($this->auth->userWithRoles(...));
            $isApi = str_starts_with($request->path(), '/api/');
            $matched = $this->router->match($request);

            // The limit belongs to the matched route, so no spelling of the address can avoid it.
            if (($matched['rate_limit'] ?? null) === 'login') {
                if (!$this->rateLimiter->hit('login:' . $request->ip(), $this->config->int('RATE_LIMIT_LOGIN_PER_15_MIN', 10), 900, $this->logLimit('login'))) {
                    throw new LoginLimitException('Too many login attempts');
                }
            } elseif ($isApi && !$this->rateLimiter->hit('api:' . $request->ip(), $this->config->int('RATE_LIMIT_API_PER_MIN', 120), 60, $this->logLimit('api'))) {
                $this->emitJsonError('rate_limited', 'Too many API requests', 429, $correlationId);
                return;
            }

            if ($matched === null) {
                if ($isApi) {
                    $this->responder->emit(Response::html('<h1>Not Found</h1>', 404), $this->securityHeaders($correlationId));
                    return;
                }

                $this->emitErrorPage(404, 'errors.not_found', $correlationId);
                return;
            }

            $handler = $matched['handler'];
            $params = $matched['params'];
            $response = $handler($request, $params);

            $this->responder->emit($response, $this->securityHeaders($correlationId));
        } catch (InvalidInputException $e) {
            if (str_starts_with($request->path(), '/api/')) {
                $this->emitJsonError('validation_error', $e->getMessage(), 422, $correlationId);
                return;
            }

            $this->emitErrorPage(400, 'errors.invalid_input', $correlationId, 'errors.title_500');
        } catch (LoginLimitException $e) {
            if (str_starts_with($request->path(), '/api/')) {
                $this->emitJsonError('rate_limited', $e->getMessage(), 429, $correlationId);
                return;
            }

            $this->emitErrorPage(429, 'errors.login_limit', $correlationId);
        } catch (\RuntimeException $e) {
            if (str_starts_with($request->path(), '/api/')) {
                $isAuth = $e->getMessage() === 'Unauthorized' || $e->getMessage() === 'Authentication required';
                $code = $isAuth ? 401 : 400;
                $label = $isAuth ? 'unauthorized' : 'runtime_error';
                $msg = $isAuth ? $e->getMessage() : 'Request failed';
                $this->emitJsonError($label, $msg, $code, $correlationId);
                return;
            }

            if ($e->getMessage() === 'Authentication required') {
                $this->responder->emit(Response::redirect('/login'), $this->securityHeaders($correlationId));
                return;
            }

            if ($e instanceof CsrfException) {
                $this->logger->warning('csrf_rejected', ['path' => $request->path(), 'correlation_id' => $correlationId]);
                $this->emitErrorPage(400, 'errors.csrf', $correlationId);
                return;
            }

            // Database errors are RuntimeExceptions too: the details go to the log, not to the page.
            $this->logFailure($e, $request, $correlationId);
            $this->emitErrorPage(400, 'errors.server', $correlationId, 'errors.title_500', $e);
        } catch (\Throwable $e) {
            $this->logFailure($e, $request, $correlationId);

            if (str_starts_with($request->path(), '/api/')) {
                $this->emitJsonError('server_error', 'Unexpected server error', 500, $correlationId);
                return;
            }

            $this->emitErrorPage(500, 'errors.server', $correlationId, null, $e);
        }
    }

    public function queue(): QueueService
    {
        return $this->queue;
    }

    public function projects(): ProjectService
    {
        return $this->projectService;
    }

    public function scans(): ScanService
    {
        return $this->scanService;
    }

    public function schedules(): ScheduleService
    {
        return $this->scheduleService;
    }

    public function webhooks(): WebhookService
    {
        return $this->webhookService;
    }

    public function retention(): RetentionService
    {
        return $this->retentionService;
    }

    public function audit(): AuditService
    {
        return $this->audit;
    }

    public function auth(): AuthService
    {
        return $this->auth;
    }

    public function tokens(): TokenService
    {
        return $this->tokenService;
    }

    public function db(): Database
    {
        return $this->db;
    }

    public function logger(): JsonLogger
    {
        return $this->logger;
    }

    public function translator(): Translator
    {
        return $this->translator;
    }

    public function updater(): UpdaterService
    {
        return $this->updaterService;
    }

    /**
     * Folders outside of the application may belong to others, and the application folder itself has to stay readable.
     */
    private function restrictDataFolders(): void
    {
        $folders = [
            dirname($this->config->string('DB_ABSOLUTE_PATH')),
            dirname($this->config->string('LOG_ABSOLUTE_PATH')),
            $this->config->string('EXPORT_ABSOLUTE_PATH'),
            $this->rootPath . '/storage/updater',
        ];
        foreach ($folders as $folder) {
            if (str_starts_with(rtrim($folder, '/'), $this->rootPath . '/')) {
                PrivateFiles::restrict($folder);
            }
        }
    }

    private function registerRoutes(): void
    {
        // Web routes
        $this->router->add('GET', '/', fn(Request $r, array $p = []) => $this->web->home($r));
        $this->router->add('GET', '/index.php', fn(Request $r, array $p = []) => $this->web->home($r));
        $this->router->add('POST', '/index.php', fn(Request $r, array $p = []) => $this->web->home($r));
        $this->router->add('GET', '/login', fn(Request $r, array $p = []) => $this->web->login($r));
        $this->router->add('POST', '/login', fn(Request $r, array $p = []) => $this->web->login($r), 'login');
        $this->router->add('POST', '/logout', fn(Request $r, array $p = []) => $this->web->logout($r));
        $this->router->add('GET', '/dashboard', fn(Request $r, array $p = []) => $this->web->dashboard($r));
        $this->router->add('POST', '/projects', fn(Request $r, array $p = []) => $this->web->createProject($r));
        $this->router->add('GET', '/projects/{id}', fn(Request $r, array $p) => $this->web->showProject($r, $p));
        $this->router->add('POST', '/projects/{id}/members', fn(Request $r, array $p) => $this->web->addProjectMember($r, $p));
        $this->router->add('POST', '/projects/{id}/members/remove', fn(Request $r, array $p) => $this->web->removeProjectMember($r, $p));
        $this->router->add('POST', '/projects/{id}/notifications', fn(Request $r, array $p) => $this->web->addProjectNotification($r, $p));
        $this->router->add('POST', '/projects/{id}/scans', fn(Request $r, array $p) => $this->web->createScan($r, $p));
        $this->router->add('POST', '/projects/{id}/saved-views', fn(Request $r, array $p) => $this->web->saveView($r, $p));
        $this->router->add('POST', '/projects/{id}/schedules', fn(Request $r, array $p) => $this->web->createSchedule($r, $p));
        $this->router->add('GET', '/scans/{id}', fn(Request $r, array $p) => $this->web->showScan($r, $p));
        $this->router->add('POST', '/scans/{id}/cancel', fn(Request $r, array $p) => $this->web->cancelScan($r, $p));
        $this->router->add('GET', '/scans/{scanId}/export', fn(Request $r, array $p) => $this->web->exportScan($r, $p));
        $this->router->add('GET', '/exports/{id}', fn(Request $r, array $p) => $this->web->downloadExport($r, $p));
        $this->router->add('POST', '/settings', fn(Request $r, array $p = []) => $this->web->saveSettings($r));
        $this->router->add('POST', '/settings/updater/check', fn(Request $r, array $p = []) => $this->web->postUpdaterCheck($r));
        $this->router->add('POST', '/settings/updater/apply', fn(Request $r, array $p = []) => $this->web->postUpdaterApply($r));
        $this->router->add('POST', '/api-tokens', fn(Request $r, array $p = []) => $this->web->createApiToken($r));

        // API routes
        $this->router->add('POST', '/api/v1/auth/login', fn(Request $r, array $p = []) => $this->api->login($r), 'login');
        $this->router->add('POST', '/api/v1/auth/logout', fn(Request $r, array $p = []) => $this->api->logout($r));
        $this->router->add('GET', '/api/v1/tokens', fn(Request $r, array $p = []) => $this->api->listTokens($r));
        $this->router->add('POST', '/api/v1/tokens/{tokenId}/revoke', fn(Request $r, array $p) => $this->api->revokeToken($r, $p));
        $this->router->add('POST', '/api/v1/projects/{projectId}/members/remove', fn(Request $r, array $p) => $this->api->removeProjectMember($r, $p));
        $this->router->add('POST', '/api/v1/projects', fn(Request $r, array $p = []) => $this->api->createProject($r));
        $this->router->add('POST', '/api/v1/scans', fn(Request $r, array $p = []) => $this->api->createScan($r));
        $this->router->add('GET', '/api/v1/scans/{scanId}', fn(Request $r, array $p) => $this->api->showScan($r, $p));
        $this->router->add('GET', '/api/v1/scans/{scanId}/results', fn(Request $r, array $p) => $this->api->scanResults($r, $p));
        $this->router->add('POST', '/api/v1/scans/{scanId}/cancel', fn(Request $r, array $p) => $this->api->cancelScan($r, $p));
        $this->router->add('POST', '/api/v1/schedules', fn(Request $r, array $p = []) => $this->api->createSchedule($r));
        $this->router->add('GET', '/api/v1/exports/{exportId}', fn(Request $r, array $p) => $this->api->downloadExport($r, $p));
        $this->router->add('POST', '/api/v1/webhooks/test', fn(Request $r, array $p = []) => $this->api->testWebhook($r));

        // Operational route
        $this->router->add('GET', '/health', fn(Request $r, array $p = []) => Response::json(['status' => 'ok', 'time' => gmdate('c')]));
    }

    private function logLimit(string $limit): \Closure
    {
        return fn () => $this->audit->log(null, 'rate_limit.exceeded', null, null, ['limit' => $limit]);
    }

    /**
     * @return array<string, string>
     */
    private function securityHeaders(string $correlationId): array
    {
        return SecurityHeaders::ALL + ['X-Correlation-Id' => $correlationId];
    }

    /**
     * Tells the browser to use HTTPS only from now on. "localhost" is left out: the rule would hit every other project on it.
     *
     * @return array<string, string>
     */
    private function transportHeaders(Request $request): array
    {
        $isLocal = $request->hostName() === 'localhost' || str_ends_with($request->hostName(), '.localhost');
        if (!$request->isSecure() || $isLocal) {
            return [];
        }

        return ['Strict-Transport-Security' => 'max-age=' . max(0, $this->config->int('SECURITY_HSTS_SECONDS', 31536000))];
    }

    /**
     * Names in APP_ALLOWED_HOSTS and the one of APP_URL. Empty if APP_ALLOWED_HOSTS is not set, then every name is accepted.
     *
     * @return array<int, string>
     */
    private function allowedHosts(): array
    {
        $hosts = $this->config->list('APP_ALLOWED_HOSTS');

        return $hosts === [] ? [] : array_map(Request::nameOf(...), [...$hosts, (string) parse_url($this->config->string('APP_URL'), PHP_URL_HOST)]);
    }

    /**
     * Host for the redirect to HTTPS. It comes from the configuration; the Host header may be forged and end up in a shared cache.
     */
    private function httpsAuthority(Request $request): string
    {
        if (in_array($request->hostName(), $this->allowedHosts(), true)) {
            return $request->hostName();
        }

        $url = parse_url($this->config->string('APP_URL')) ?: [];
        // The port of an http address does not speak HTTPS.
        $port = isset($url['port']) && strtolower($url['scheme'] ?? '') === 'https' ? ':' . $url['port'] : '';

        return ($url['host'] ?? 'localhost') . $port;
    }

    /**
     * Error card for web requests. With APP_DEBUG the message of $cause replaces the translated text.
     */
    private function emitErrorPage(
        int $status,
        string $messageKey,
        string $correlationId,
        ?string $titleKey = null,
        ?\Throwable $cause = null
    ): void {
        try {
            $locale = $this->session->locale();
            $message = $cause !== null && $this->config->bool('APP_DEBUG', false)
                ? $cause->getMessage()
                : $this->translator->trans($messageKey, [], $locale);
            $title = $titleKey === null ? null : $this->translator->trans($titleKey, [], $locale);
            $reference = in_array($status, [400, 500], true) ? $correlationId : null;

            $response = Response::html($this->web->renderError($status, $message, $title, $reference), $status);
        } catch (\Throwable $e) {
            // The card itself failed. Plain markup without templates or catalogs, so this cannot fail again.
            $this->logger->error('error_page_failed', ['message' => $e->getMessage(), 'correlation_id' => $correlationId]);
            $response = Response::html(
                '<!doctype html><title>500</title><h1>500 Internal Server Error</h1><p>' . ViewFormatter::escape($correlationId) . '</p>',
                500
            );
        }

        $this->responder->emit($response, $this->securityHeaders($correlationId));
    }

    private function logFailure(\Throwable $e, Request $request, string $correlationId): void
    {
        $this->logger->error('request_failed', [
            'message' => $e->getMessage(),
            'trace' => $this->config->bool('APP_DEBUG', false) ? $e->getTraceAsString() : null,
            'path' => $request->path(),
            'correlation_id' => $correlationId,
        ]);
    }

    private function emitJsonError(string $code, string $message, int $status, string $correlationId): void
    {
        $this->responder->emit(
            Response::json([
                'error' => [
                    'code' => $code,
                    'message' => $message,
                    'correlation_id' => $correlationId,
                ],
            ], $status),
            $this->securityHeaders($correlationId)
        );
    }
}
