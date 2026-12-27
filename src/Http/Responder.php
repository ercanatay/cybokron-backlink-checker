<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

final class Responder
{
    /**
     * Drops anything already in the active output buffer, so a response consists of its own body only.
     *
     * @param array<string, string> $securityHeaders
     */
    public function emit(Response $response, array $securityHeaders = []): void
    {
        if (ob_get_level() > 0) {
            ob_clean();
        }

        http_response_code($response->status);

        $headers = array_merge($response->headers, $securityHeaders);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo $response->body;
    }
}
