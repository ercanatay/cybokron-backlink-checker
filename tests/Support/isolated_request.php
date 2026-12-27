<?php

declare(strict_types=1);

/**
 * Handles one web request with its own process, database and session.
 *
 * @param array<string, mixed> $options method, session, post, csrf, server, sql, query, env, errorTemplate, templates (replacements by file name)
 * @return array{status: int, headers: array<string, string>, body: string, session: array<string, mixed>, rows: array<int, array<string, mixed>>, log: string} rows holds the result of query after the request
 */
return static function (string $path, array $options = []): array {
    $root = dirname(__DIR__, 2);
    $dir = sys_get_temp_dir() . '/backlink_checker_request_' . uniqid('', true);
    mkdir($dir . '/templates/partials', 0775, true);

    $appRoot = $root;
    if (isset($options['errorTemplate'])) {
        $appRoot = $dir;
        symlink($root . '/migrations', $dir . '/migrations');
        symlink($root . '/resources', $dir . '/resources');
        file_put_contents($dir . '/templates/error.php', $options['errorTemplate']);
    }
    if (isset($options['templates'])) {
        $appRoot = $dir;
        rmdir($dir . '/templates/partials');
        foreach (['migrations', 'resources', 'templates/partials', 'templates/error.php'] as $link) {
            symlink($root . '/' . $link, $dir . '/' . $link);
        }
        foreach ($options['templates'] as $name => $content) {
            file_put_contents($dir . '/templates/' . $name, $content);
        }
    }

    $env = ($options['env'] ?? []) + [
        'DB_PATH' => $dir . '/app.sqlite',
        'LOG_PATH' => $dir . '/app.log',
        'APP_DEBUG' => 'false',
        'APP_DEFAULT_LOCALE' => 'en-US',
        'RATE_LIMIT_LOGIN_PER_15_MIN' => '100',
        'SECURITY_FORCE_HTTPS' => 'false',
    ];

    try {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'session.save_path=' . $dir, $root . '/tests/Support/run_request.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env + getenv()
        );
        fwrite($pipes[0], json_encode([
            'root' => $appRoot,
            'method' => $options['method'] ?? 'GET',
            'path' => $path,
            'session' => $options['session'] ?? [],
            'post' => $options['post'] ?? [],
            'csrf' => $options['csrf'] ?? true,
            'server' => $options['server'] ?? [],
            'sql' => $options['sql'] ?? [],
            'query' => $options['query'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $result['log'] = (string) @file_get_contents($dir . '/app.log');

        return $result;
    } finally {
        @unlink($dir . '/migrations');
        @unlink($dir . '/resources');
        @unlink($dir . '/templates/partials');
        array_map('unlink', glob($dir . '/templates/*.php') ?: []);
        array_map('unlink', array_filter(glob($dir . '/*') ?: [], 'is_file'));
        @rmdir($dir . '/templates/partials');
        @rmdir($dir . '/templates');
        @rmdir($dir);
    }
};
