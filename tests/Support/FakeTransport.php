<?php

declare(strict_types=1);

namespace BacklinkChecker\Tests\Support;

/**
 * Replaces the cURL call inside HttpClient. SSRF checks still run, so tests use
 * a public IP literal (no DNS lookup, no traffic) as the host.
 */
final class FakeTransport
{
    public const HOST = '93.184.216.34';

    /** @var array<int, array<int, mixed>> */
    public array $requests = [];

    /**
     * @param array<int, array{status?: int, headers?: array<int, string>, body?: string, error?: string}> $responses
     */
    public function __construct(private array $responses)
    {
    }

    /**
     * @param array<int, mixed> $options
     * @return array{raw: string|false, error: string, status: int, header_size: int}
     */
    public function __invoke(array $options): array
    {
        $this->requests[] = $options;
        $response = array_shift($this->responses) ?? throw new \LogicException('Unexpected HTTP request: ' . $options[CURLOPT_URL]);

        if (isset($response['error'])) {
            return ['raw' => false, 'error' => $response['error'], 'status' => 0, 'header_size' => 0];
        }

        $status = $response['status'] ?? 200;
        $head = "HTTP/1.1 {$status} Test\r\n" . implode('', array_map(static fn(string $h): string => $h . "\r\n", $response['headers'] ?? [])) . "\r\n";

        return ['raw' => $head . ($response['body'] ?? ''), 'error' => '', 'status' => $status, 'header_size' => strlen($head)];
    }

    public function header(int $request, string $name): ?string
    {
        foreach ($this->requests[$request][CURLOPT_HTTPHEADER] ?? [] as $line) {
            [$key, $value] = explode(':', $line, 2);
            if (strcasecmp($key, $name) === 0) {
                return trim($value);
            }
        }

        return null;
    }
}
