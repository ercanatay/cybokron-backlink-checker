<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;
use BacklinkChecker\Support\Uuid;

final class WebhookService
{
    public const MIN_SECRET_LENGTH = 16;

    /** Values that .env.example has or had. */
    private const PUBLIC_SECRETS = ['', 'change_webhook_secret'];

    public function __construct(
        private readonly HttpClient $http,
        private readonly Database $db,
        private readonly Config $config
    ) {
    }

    public static function isStrongSecret(string $secret): bool
    {
        return strlen($secret) >= self::MIN_SECRET_LENGTH && !in_array($secret, self::PUBLIC_SECRETS, true);
    }

    public static function newSecret(): string
    {
        return 'whsec_' . bin2hex(random_bytes(24));
    }

    /**
     * Delivers a queued `webhook.deliver` job. Returns null when the notification no longer exists.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $jobPayload
     * @return array{success: bool, status_code: int, response: string}|null
     */
    public function deliverJob(array $job, array $jobPayload): ?array
    {
        $notification = $this->db->fetchOne(
            'SELECT * FROM notifications WHERE id = ?',
            [(int) ($jobPayload['notification_id'] ?? 0)]
        );
        if ($notification === null) {
            return null;
        }

        // The job row counts failed attempts; the payload is never rewritten on retry.
        $attempt = (int) ($job['attempts'] ?? 0) + 1;

        // The id of the job stays the same for every attempt, so the receiver can recognize a repeated delivery.
        return $this->deliver($notification, is_array($jobPayload['payload'] ?? null) ? $jobPayload['payload'] : [], $attempt, (string) ($job['correlation_id'] ?? ''));
    }

    /**
     * @param array<string, mixed> $notification
     * @param array<string, mixed> $payload
     * @return array{success: bool, status_code: int, response: string}
     */
    public function deliver(array $notification, array $payload, int $attempt = 1, string $deliveryId = ''): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $deliveryId = $deliveryId !== '' ? $deliveryId : Uuid::v4();
        $secret = $this->signingSecret($notification);

        $response = $this->http->postJson(
            (string) $notification['destination'],
            $payload,
            ($secret === null ? [] : $this->signatureHeaders($secret, $deliveryId, $body, time())) + [
                'X-Backlink-Delivery' => $deliveryId,
                'X-Backlink-Event' => (string) ($payload['event'] ?? 'scan.completed'),
                'X-Backlink-Attempt' => (string) $attempt,
            ]
        );

        $responseText = $response['body'] !== '' ? $response['body'] : (string) ($response['error'] ?? '');
        $success = ($response['status'] ?? 0) >= 200 && ($response['status'] ?? 0) < 300;

        if ((int) ($notification['id'] ?? 0) > 0) {
            $this->db->execute(
                'INSERT INTO webhook_deliveries(notification_id, scan_id, endpoint, payload_json, status_code, attempt, success, response_excerpt, created_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $notification['id'],
                    $payload['scan']['id'] ?? null,
                    $notification['destination'],
                    $body,
                    (int) ($response['status'] ?? 0),
                    $attempt,
                    $success ? 1 : 0,
                    substr($responseText, 0, 1000),
                    gmdate('c'),
                ]
            );
        }

        return [
            'success' => $success,
            'status_code' => (int) ($response['status'] ?? 0),
            'response' => $responseText,
        ];
    }

    /**
     * Which secret a notification uses: its own, the shared one, or none.
     *
     * @param array<string, mixed> $notification
     */
    public function secretSource(array $notification): string
    {
        return match (true) {
            $this->signingSecret($notification) === null => 'nothing',
            (string) ($notification['secret'] ?? '') !== '' => 'its own secret',
            default => 'WEBHOOK_SIGNING_SECRET',
        };
    }

    /**
     * The signature of version 1 only covers the body, so a recorded request stays valid forever.
     * Version 2 also covers the time and the id of the delivery. Version 1 is only sent if the installation asks for it.
     *
     * @return array<string, string>
     */
    private function signatureHeaders(string $secret, string $deliveryId, string $body, int $time): array
    {
        $headers = ['X-Backlink-Signature-V2' => 't=' . $time . ',v2=' . hash_hmac('sha256', $time . '.' . $deliveryId . '.' . $body, $secret)];
        if ($this->config->bool('WEBHOOK_LEGACY_SIGNATURE', false)) {
            $headers['X-Backlink-Signature'] = hash_hmac('sha256', $body, $secret);
        }

        return $headers;
    }

    /**
     * A signature with an empty or published secret proves nothing, so the request is sent without one instead.
     *
     * @param array<string, mixed> $notification
     */
    private function signingSecret(array $notification): ?string
    {
        $secret = (string) ($notification['secret'] ?? '');
        // The shared secret is only for saved notifications without one of their own. A test to any address must not get a signature with it.
        if ($secret === '' && (int) ($notification['id'] ?? 0) > 0) {
            $secret = $this->config->string('WEBHOOK_SIGNING_SECRET');
        }

        return in_array($secret, self::PUBLIC_SECRETS, true) ? null : $secret;
    }
}
