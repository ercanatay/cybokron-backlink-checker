<?php

declare(strict_types=1);

namespace BacklinkChecker\Security;

/**
 * Prevents Server-Side Request Forgery (SSRF) by blocking requests to
 * internal/private networks, loopback, link-local, and cloud metadata endpoints.
 *
 * A check alone is not enough, because the name can resolve to another address when the request is sent.
 * Callers must connect to the addresses returned by resolve(); HttpClient does this for every request and redirect.
 */
final class SsrfGuard
{
    public const DEFAULT_PORTS = [80, 443];

    /** Special-purpose IPv4 blocks (IANA registry), multicast, and the Azure platform address. */
    private const BLOCKED_IPV4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '168.63.129.16/32', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** Only global unicast is allowed. Mapped, NAT64, unique local, link-local and multicast addresses are outside of it. */
    private const GLOBAL_IPV6 = '2000::/3';

    /** Special-purpose blocks inside global unicast: IETF protocols with Teredo, documentation, 6to4. */
    private const BLOCKED_IPV6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    /**
     * Validates that a URL targets a public, external address.
     *
     * @throws \InvalidArgumentException if the URL is invalid or targets a private/reserved address
     */
    public static function assertExternalUrl(string $url): void
    {
        self::resolve($url);
    }

    /**
     * Validates the URL and every address its host resolves to.
     *
     * @param (callable(string): array<int, string>)|null $resolver Returns the IPv4 and IPv6 addresses of a host name
     * @param array<int, int> $allowedPorts
     * @return array{host: string, port: int, ips: array<int, string>}
     * @throws \InvalidArgumentException if the URL is invalid or targets a private/reserved address
     */
    public static function resolve(string $url, ?callable $resolver = null, array $allowedPorts = self::DEFAULT_PORTS): array
    {
        // parse_url() silently replaces control characters, so the checked host would not be the requested one.
        $parts = preg_match('/[\x00-\x1f\x7f]/', $url) === 1 ? false : parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Invalid URL');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new \InvalidArgumentException('Only HTTP(S) URLs are allowed');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, $allowedPorts, true)) {
            throw new \InvalidArgumentException('Port ' . $port . ' is not allowed');
        }

        $host = strtolower((string) $parts['host']);
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $ips = [$literal];
        } elseif (preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*\.?$/D', $host) !== 1 || preg_match('/(^|\.)(\d+|0x[0-9a-f]*)\.?$/D', $host) === 1) {
            // The second pattern matches other spellings of an IPv4 address, such as 0x7f.1 or 2130706433.
            throw new \InvalidArgumentException('Invalid URL');
        } else {
            $ips = array_values(array_unique(($resolver ?? self::lookup(...))($host)));
        }

        if ($ips === []) {
            throw new \InvalidArgumentException('Unable to resolve hostname');
        }

        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                throw new \InvalidArgumentException('URLs targeting internal networks are not allowed');
            }
        }

        return ['host' => $host, 'port' => $port, 'ips' => $ips];
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return !self::inAnyRange($ip, self::BLOCKED_IPV4);
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && self::inAnyRange($ip, [self::GLOBAL_IPV6])
            && !self::inAnyRange($ip, self::BLOCKED_IPV6);
    }

    /**
     * @param array<int, string> $ranges Addresses or CIDR blocks of both families; entries that are neither match nothing
     */
    public static function isInRanges(string $ip, array $ranges): bool
    {
        $length = strlen((string) @inet_pton($ip));
        if ($length === 0) {
            return false;
        }

        foreach ($ranges as $range) {
            [$network, $bits] = explode('/', $range, 2) + [1 => (string) ($length * 8)];
            if (strlen((string) @inet_pton($network)) === $length && ctype_digit($bits) && (int) $bits <= $length * 8
                && self::inAnyRange($ip, [$network . '/' . $bits])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private static function lookup(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }

        return $ips;
    }

    /**
     * @param array<int, string> $ranges CIDR blocks of the same address family as $ip
     */
    private static function inAnyRange(string $ip, array $ranges): bool
    {
        $address = (string) inet_pton($ip);
        foreach ($ranges as $range) {
            [$network, $bits] = explode('/', $range);
            $mask = str_pad(str_repeat("\xff", intdiv((int) $bits, 8)) . chr((0xff << (8 - (int) $bits % 8)) & 0xff), strlen($address), "\0");
            $mask = substr($mask, 0, strlen($address));
            if (($address & $mask) === ((string) inet_pton($network) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
