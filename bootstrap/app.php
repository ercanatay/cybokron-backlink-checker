<?php

declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

use BacklinkChecker\App;
use BacklinkChecker\Exceptions\ConfigurationException;
use BacklinkChecker\Http\SecurityHeaders;

// Diagnostics belong in the error log. Printed into a response they reveal paths and are sent before the security headers.
ini_set('display_errors', PHP_SAPI === 'cli' ? 'stderr' : '0');
ini_set('log_errors', PHP_SAPI === 'cli' ? '0' : '1');

// Errors before App::run() can answer, such as an unreadable database.
set_exception_handler(static function (Throwable $e): void {
    $needsSetup = $e instanceof ConfigurationException;
    $details = $e->getMessage() . ($needsSetup ? '' : ' (' . $e->getFile() . ':' . $e->getLine() . ')');
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Error: ' . $details . PHP_EOL);
        exit(1);
    }

    error_log('Backlink Checker could not start: ' . $details);
    http_response_code($needsSetup ? 503 : 500);
    SecurityHeaders::send(['Content-Type' => 'text/html; charset=utf-8']);
    echo $needsSetup
        ? '<!doctype html><title>503</title><h1>Setup is not complete</h1><p>Run <code>php bin/migrate.php</code> on the server to see what is missing.</p>'
        : '<!doctype html><title>500</title><h1>500 Internal Server Error</h1><p>The application could not start. The server error log has the reason.</p>';
});

function backlink_checker_app(): App
{
    static $app = null;
    if ($app instanceof App) {
        return $app;
    }

    $app = new App(dirname(__DIR__));

    return $app;
}
