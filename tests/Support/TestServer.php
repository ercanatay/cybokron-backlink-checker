<?php

declare(strict_types=1);

namespace BacklinkChecker\Tests\Support;

/**
 * PHP's built-in server on a free local port, for behavior that only exists in a real HTTP response.
 * PHP runs with display_errors on, the default of a server without a php.ini.
 */
final class TestServer
{
    public const EMAIL = 'admin@example.com';
    public const PASSWORD = 'correct-horse-battery';

    public readonly int $port;
    public readonly string $dir;

    /** @var resource */
    private $process;

    private \CurlHandle $client;

    /**
     * @param array<string, string> $env
     * @param string|null $router Router script; without one the application is served
     */
    public function __construct(array $env = [], ?string $router = null)
    {
        $root = dirname(__DIR__, 2);
        $this->dir = sys_get_temp_dir() . '/backlink_checker_server_' . uniqid('', true);
        mkdir($this->dir, 0775, true);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $command = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'output_buffering=0', '-d', 'error_log=' . $this->dir . '/php.log', '-d', 'session.save_path=' . $this->dir, '-S', '127.0.0.1:' . $this->port];
        array_push($command, ...($router === null ? ['-t', $root . '/public'] : ['-t', $this->dir, $router]));
        $this->process = proc_open($command, [['file', '/dev/null', 'r'], ['file', $this->dir . '/server.log', 'a'], ['file', $this->dir . '/server.log', 'a']], $pipes, $root, $env + [
            'DB_PATH' => $this->dir . '/app.sqlite',
            'LOG_PATH' => $this->dir . '/app.log',
            'EXPORT_PATH' => $this->dir . '/exports',
            'APP_DEBUG' => 'false',
            'COOKIE_SECURE' => 'false',
            'SESSION_NAME' => 'blc_sec_test',
            'BOOTSTRAP_ADMIN_EMAIL' => self::EMAIL,
            'BOOTSTRAP_ADMIN_PASSWORD' => self::PASSWORD,
        ] + getenv());

        $this->client = curl_init();
        for ($i = 0; $i < 100; $i++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $code, $message, 0.1);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(50_000);
        }
        throw new \RuntimeException('Test server did not start');
    }

    /**
     * Cookies are kept between requests.
     *
     * @param string|null $body URL-encoded form fields; makes the request a POST
     * @param array<int, string> $headers
     * @param bool $isHead Sends a HEAD request
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function request(string $path, ?string $body = null, array $headers = [], bool $isHead = false): array
    {
        $received = [];
        curl_reset($this->client);
        curl_setopt_array($this->client, [
            CURLOPT_URL => 'http://127.0.0.1:' . $this->port . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => '',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => static function ($client, string $line) use (&$received): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $received[strtolower($name)] = trim($value);
                }

                return strlen($line);
            },
        ] + ($isHead ? [CURLOPT_NOBODY => true] : []) + ($body === null ? [] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]));
        $content = (string) curl_exec($this->client);

        return ['status' => (int) curl_getinfo($this->client, CURLINFO_RESPONSE_CODE), 'headers' => $received, 'body' => $content];
    }

    public function csrf(string $path): string
    {
        preg_match('/name="_csrf" value="([0-9a-f]+)"/', $this->request($path)['body'], $match);

        return $match[1] ?? '';
    }

    public function login(): void
    {
        $response = $this->request('/login', http_build_query(['_csrf' => $this->csrf('/login'), 'email' => self::EMAIL, 'password' => self::PASSWORD]));
        if ($response['status'] !== 302) {
            throw new \RuntimeException('Test login failed with status ' . $response['status']);
        }
    }

    /**
     * PHP's error log.
     */
    public function log(): string
    {
        return (string) @file_get_contents($this->dir . '/php.log');
    }

    public function __destruct()
    {
        proc_terminate($this->process);
        proc_close($this->process);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }
}
