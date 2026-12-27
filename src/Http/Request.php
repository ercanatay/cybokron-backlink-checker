<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

final class Request
{
    /**
     * @param array<string, string> $server
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $cookies
     */
    public function __construct(
        public readonly array $server,
        public readonly array $query,
        public readonly array $post,
        public readonly array $cookies,
        public readonly string $rawBody
    ) {
    }

    public static function fromGlobals(): self
    {
        return new self($_SERVER, $_GET, $_POST, $_COOKIE, file_get_contents('php://input') ?: '');
    }

    public function method(): string
    {
        return strtoupper($this->server['REQUEST_METHOD'] ?? 'GET');
    }

    /**
     * Path without trailing slashes. Routing, rate limits and logs all use this value, so "/login/" is "/login" everywhere.
     */
    public function path(): string
    {
        $uri = $this->server['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);

        return is_string($path) ? (rtrim($path, '/') ?: '/') : '/';
    }

    public function host(): string
    {
        return (string) ($this->server['HTTP_HOST'] ?? 'localhost');
    }

    /**
     * Name in the Host header, in lower case and without the port. The visitor chooses it, so it must be checked before it is used.
     */
    public function hostName(): string
    {
        return self::nameOf($this->host());
    }

    public static function nameOf(string $host): string
    {
        return rtrim(strtolower((string) preg_replace('/:\d*$/', '', trim($host))), '.');
    }

    public function isSecure(): bool
    {
        return self::isHttps($this->server);
    }

    /**
     * @param array<string, mixed> $server
     */
    public static function isHttps(array $server): bool
    {
        return !in_array(strtolower((string) ($server['HTTPS'] ?? '')), ['', 'off'], true);
    }

    /**
     * @param array<string, mixed> $server
     */
    public function withServer(array $server): self
    {
        return new self($server, $this->query, $this->post, $this->cookies, $this->rawBody);
    }

    public function isJson(): bool
    {
        $contentType = strtolower((string) ($this->server['CONTENT_TYPE'] ?? ''));

        return str_contains($contentType, 'application/json');
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        $decoded = json_decode($this->rawBody, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Fields of the request body, from JSON or a form.
     */
    public function input(): Input
    {
        return new Input($this->isJson() ? $this->json() : $this->post);
    }

    public function queryInput(): Input
    {
        return new Input($this->query);
    }

    public function header(string $key): ?string
    {
        $normalized = 'HTTP_' . strtoupper(str_replace('-', '_', $key));

        return $this->server[$normalized] ?? null;
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return (string) ($this->server['HTTP_USER_AGENT'] ?? '');
    }
}
