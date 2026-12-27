<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Config\Config;
use BacklinkChecker\Security\SsrfGuard;

final class HttpClient
{
    /** Enough for metrics and webhook answers; longer ones are cut off. */
    private const MAX_POST_RESPONSE_BYTES = 1_048_576;

    /** @var callable(array<int, mixed>, int): array{raw: string|false, error: string, status: int, header_size: int, primary_ip?: string, too_large?: bool} */
    private $transport;

    /** @var (callable(string): array<int, string>)|null */
    private $resolver;

    /**
     * @param (callable(array<int, mixed>, int): array{raw: string|false, error: string, status: int, header_size: int, primary_ip?: string, too_large?: bool})|null $transport
     *        Receives the cURL options and the size limit; defaults to a real cURL request.
     * @param (callable(string): array<int, string>)|null $resolver Returns the addresses of a host name; defaults to DNS.
     */
    public function __construct(private readonly Config $config, ?callable $transport = null, ?callable $resolver = null)
    {
        $this->transport = $transport ?? new CurlTransport();
        $this->resolver = $resolver;
    }

    /**
     * @return array{ok: bool, status: int, headers: array<string, string>, body: string, redirect_chain: array<int, string>, final_url: string, error: string|null}
     */
    public function getWithRedirects(string $url): array
    {
        $current = $url;
        $chain = [];
        $maxRedirects = $this->config->int('SCAN_MAX_REDIRECTS', 5);

        for ($i = 0; $i <= $maxRedirects; $i++) {
            $response = $this->singleGet($current);
            if (!$response['ok']) {
                $response['redirect_chain'] = $chain;
                $response['final_url'] = $current;
                return $response;
            }

            $status = $response['status'];
            if ($status >= 300 && $status < 400) {
                $location = $response['headers']['location'] ?? '';
                if ($location === '') {
                    $response['redirect_chain'] = $chain;
                    $response['final_url'] = $current;
                    return $response;
                }

                $resolved = $this->resolveLocation($current, $location);
                $chain[] = $resolved;
                $current = $resolved;
                continue;
            }

            $response['redirect_chain'] = $chain;
            $response['final_url'] = $current;
            return $response;
        }

        return [
            'ok' => false,
            'status' => 0,
            'headers' => [],
            'body' => '',
            'redirect_chain' => $chain,
            'final_url' => $current,
            'error' => 'Too many redirects',
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array{ok: bool, status: int, headers: array<string, string>, body: string, error: string|null}
     */
    public function postJson(string $url, array $payload, array $headers = []): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $headerLines = [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($body),
        ];

        foreach ($headers as $key => $value) {
            $headerLines[] = $key . ': ' . $value;
        }

        $result = $this->send($url, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headerLines,
        ], self::MAX_POST_RESPONSE_BYTES);

        $raw = $result['raw'];
        $status = $result['status'];
        $headerSize = $result['header_size'];

        if ($raw === false) {
            return ['ok' => false, 'status' => $status, 'headers' => [], 'body' => '', 'error' => $result['error'] ?: 'Unknown cURL error'];
        }

        $headerBlock = substr($raw, 0, $headerSize);
        $responseBody = substr($raw, $headerSize);

        return [
            'ok' => $status >= 200 && $status < 500,
            'status' => $status,
            'headers' => $this->parseHeaders($headerBlock),
            'body' => $responseBody,
            'error' => $status >= 500 ? 'Upstream server error' : null,
        ];
    }

    /**
     * @return array{ok: bool, status: int, headers: array<string, string>, body: string, error: string|null}
     */
    private function singleGet(string $url): array
    {
        $maxBytes = max(1, $this->config->int('SCAN_MAX_RESPONSE_BYTES', 5_242_880));
        $result = $this->send($url, [
            CURLOPT_USERAGENT => $this->config->string('SCAN_USER_AGENT', 'CybokronBacklinkCheckerBot/2.0'),
        ], $maxBytes);

        $raw = $result['raw'];
        $status = $result['status'];
        $headerSize = $result['header_size'];

        if ($raw === false || !empty($result['too_large'])) {
            return [
                'ok' => false,
                'status' => $status,
                'headers' => [],
                'body' => '',
                'error' => $raw === false ? ($result['error'] ?: 'Unknown cURL error') : 'Response is larger than ' . $maxBytes . ' bytes',
            ];
        }

        $headerBlock = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);

        return [
            'ok' => $status > 0,
            'status' => $status,
            'headers' => $this->parseHeaders($headerBlock),
            'body' => $body,
            'error' => null,
        ];
    }

    /**
     * The only way out: checks the target, then connects to exactly the addresses that were checked.
     *
     * @param array<int, mixed> $options
     * @return array{raw: string|false, error: string, status: int, header_size: int, primary_ip?: string, too_large?: bool}
     */
    private function send(string $url, array $options, int $maxBytes): array
    {
        try {
            $target = SsrfGuard::resolve($url, $this->resolver, $this->allowedPorts());
        } catch (\InvalidArgumentException $e) {
            return ['raw' => false, 'error' => 'SSRF: ' . $e->getMessage(), 'status' => 0, 'header_size' => 0];
        }

        $addresses = array_map(inet_pton(...), $target['ips']);
        $isChecked = static fn (string $ip): bool => in_array(@inet_pton($ip), $addresses, true);

        $options += [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // A proxy from the environment would resolve the name again.
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => max(1, $this->config->int('SCAN_TIMEOUT_SECONDS', 20)),
            CURLOPT_CONNECTTIMEOUT => max(1, $this->config->int('SCAN_CONNECT_TIMEOUT_SECONDS', 10)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADER => true,
        ];
        if (!in_array(trim($target['host'], '[]'), $target['ips'], true)) {
            $pinned = $target['port'] . ':' . implode(',', array_map(static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $target['ips']));
            // "*" also covers a host that cURL would read differently than parse_url().
            $options[CURLOPT_RESOLVE] = [$target['host'] . ':' . $pinned, '*:' . $pinned];
        }
        if (defined('CURLOPT_PREREQFUNCTION')) {
            // PHP 8.4+: runs after the connection is open and before the request is sent.
            $options[CURLOPT_PREREQFUNCTION] = static fn (\CurlHandle $ch, string $ip): int => $isChecked($ip) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
        }

        $result = ($this->transport)($options, $maxBytes);
        if (($result['primary_ip'] ?? '') !== '' && !$isChecked($result['primary_ip'])) {
            return ['raw' => false, 'error' => 'SSRF: connected to an unchecked address', 'status' => 0, 'header_size' => 0];
        }

        return $result;
    }

    /**
     * @return array<int, int>
     */
    private function allowedPorts(): array
    {
        $ports = array_filter(array_map('intval', explode(',', $this->config->string('OUTBOUND_ALLOWED_PORTS'))));

        return $ports === [] ? SsrfGuard::DEFAULT_PORTS : array_values($ports);
    }

    /**
     * @return array<string, string>
     */
    private function parseHeaders(string $headerBlock): array
    {
        $headers = [];
        $lines = preg_split('/\r\n|\r|\n/', trim($headerBlock)) ?: [];
        foreach ($lines as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }

            [$k, $v] = explode(':', $line, 2);
            $name = strtolower(trim($k));
            $value = trim($v);
            // X-Robots-Tag may be sent several times; every directive applies.
            $headers[$name] = $name === 'x-robots-tag' && isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
        }

        return $headers;
    }

    private function resolveLocation(string $current, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parts = parse_url($current);
        if (!is_array($parts)) {
            return $location;
        }

        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) ($parts['host'] ?? '');

        if ($host === '') {
            return $location;
        }

        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        if (isset($parts['port'])) {
            $host .= ':' . $parts['port'];
        }

        if (str_starts_with($location, '/')) {
            return $scheme . '://' . $host . $location;
        }

        $path = (string) ($parts['path'] ?? '/');
        $dir = rtrim(dirname($path), '/');

        return $scheme . '://' . $host . ($dir === '' ? '' : $dir) . '/' . $location;
    }
}
