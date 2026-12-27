<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Config\Config;
use BacklinkChecker\Database\Database;

final class WebhookService
{
    /** Values that .env.example has or had. */
    private const PUBLIC_SECRETS = ['', 'change_webhook_secret'];

    public function __construct(
        private readonly HttpClient $http,
        private readonly Database $db,
        private readonly Config $config
    ) {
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

        return $this->deliver($notification, is_array($jobPayload['payload'] ?? null) ? $jobPayload['payload'] : [], $attempt);
    }

    /**
     * @param array<string, mixed> $notification
     * @param array<string, mixed> $payload
     * @return array{success: bool, status_code: int, response: string}
     */
    public function deliver(array $notification, array $payload, int $attempt = 1): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $secret = $this->signingSecret($notification);

        $response = $this->http->postJson(
            (string) $notification['destination'],
            $payload,
            ($secret === null ? [] : ['X-Backlink-Signature' => hash_hmac('sha256', $body, $secret)]) + [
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
     * A signature with an empty or published secret proves nothing, so the request is sent without one instead.
     *
     * @param array<string, mixed> $notification
     */
    private function signingSecret(array $notification): ?string
    {
        $secret = (string) (($notification['secret'] ?? '') ?: $this->config->string('WEBHOOK_SIGNING_SECRET'));

        return in_array($secret, self::PUBLIC_SECRETS, true) ? null : $secret;
    }
}
