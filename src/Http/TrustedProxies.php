<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

use BacklinkChecker\Config\Config;
use BacklinkChecker\Security\SsrfGuard;

/**
 * Finds the real visitor behind a reverse proxy. Everyone can send X-Forwarded-* headers,
 * so they only count when the connection comes from an address in TRUSTED_PROXIES.
 */
final class TrustedProxies
{
    /** @var array<int, string> */
    private readonly array $ranges;

    public function __construct(Config $config)
    {
        $this->ranges = $config->bool('APP_TRUST_PROXY_HEADERS', false) ? $config->list('TRUSTED_PROXIES') : [];
    }

    /**
     * Replaces the address and the protocol of the proxy with those of the visitor.
     *
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    public function apply(array $server): array
    {
        $address = (string) ($server['REMOTE_ADDR'] ?? '');
        if (!$this->isTrusted($address)) {
            return $server;
        }

        // Every proxy adds the address that it saw at the end. From the right, the first one that is no proxy of ours is the visitor.
        foreach (array_reverse(explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''))) as $entry) {
            $entry = trim($entry);
            if (filter_var($entry, FILTER_VALIDATE_IP) === false) {
                break;
            }
            $address = $entry;
            if (!$this->isTrusted($entry)) {
                break;
            }
        }
        $server['REMOTE_ADDR'] = $address;

        $protocols = explode(',', strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')));
        $protocol = trim(end($protocols));
        if ($protocol === 'https' || $protocol === 'http') {
            $server['HTTPS'] = $protocol === 'https' ? 'on' : 'off';
        }

        return $server;
    }

    private function isTrusted(string $address): bool
    {
        return SsrfGuard::isInRanges($address, $this->ranges);
    }
}
