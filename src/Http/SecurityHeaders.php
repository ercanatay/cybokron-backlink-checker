<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

final class SecurityHeaders
{
    public const ALL = [
        'X-Frame-Options' => 'DENY',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
        'Content-Security-Policy' => "default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none';",
    ];

    /**
     * @param array<string, string> $extra
     */
    public static function send(array $extra = []): void
    {
        header_remove('X-Powered-By');
        foreach (self::ALL + $extra as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}
