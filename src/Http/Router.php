<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

final class Router
{
    /**
     * @var array<int, array{method: string, pattern: string, handler: callable, rate_limit: string|null}>
     */
    private array $routes = [];

    /**
     * @param string|null $rateLimit Name of the limit for this route; without one the default of its section applies
     */
    public function add(string $method, string $pattern, callable $handler, ?string $rateLimit = null): void
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'handler' => $handler,
            'rate_limit' => $rateLimit,
        ];
    }

    /**
     * @return array{handler: callable, params: array<string, string>, rate_limit: string|null}|null
     */
    public function match(Request $request): ?array
    {
        $method = $request->method();
        $path = $request->path();

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            $pattern = rtrim($route['pattern'], '/') ?: '/';
            $regex = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $pattern);
            if ($regex === null) {
                continue;
            }

            $regex = '#^' . $regex . '$#D';
            if (!preg_match($regex, $path, $matches)) {
                continue;
            }

            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }

            return ['handler' => $route['handler'], 'params' => $params, 'rate_limit' => $route['rate_limit']];
        }

        return null;
    }
}
