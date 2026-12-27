<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

/**
 * Sends one request with cURL and stops reading when the response is larger than the limit.
 */
final class CurlTransport
{
    /**
     * @param array<int, mixed> $options
     * @param int $maxBytes Limit for headers and body together
     * @return array{raw: string|false, error: string, status: int, header_size: int, primary_ip: string, too_large: bool}
     *         raw holds the bytes received so far when too_large is set
     */
    public function __invoke(array $options, int $maxBytes): array
    {
        $raw = '';
        $tooLarge = false;

        $ch = curl_init();
        curl_setopt_array($ch, $options);
        // CURLOPT_MAXFILESIZE only knows announced sizes, so the bytes are counted as they arrive.
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function (\CurlHandle $ch, string $chunk) use (&$raw, &$tooLarge, $maxBytes): int {
            if (strlen($raw) + strlen($chunk) > $maxBytes) {
                $tooLarge = true;
                return 0;
            }
            $raw .= $chunk;

            return strlen($chunk);
        });

        $ok = curl_exec($ch) !== false;

        return [
            'raw' => $ok || $tooLarge ? $raw : false,
            'error' => curl_error($ch),
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'header_size' => (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE),
            'primary_ip' => (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP),
            'too_large' => $tooLarge,
        ];
    }
}
