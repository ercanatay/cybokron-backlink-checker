<?php

declare(strict_types=1);

namespace BacklinkChecker\Services;

use BacklinkChecker\Database\Database;
use BacklinkChecker\Http\Request;

/**
 * Who did what, when and from where. Passwords, tokens, secrets and e-mail addresses do not belong into an entry.
 */
final class AuditService
{
    private ?string $ip = null;
    private ?string $userAgent = null;
    private ?string $correlationId = null;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * All entries from now on belong to this request. Without one, they come from the command line or the worker.
     */
    public function setRequest(Request $request, string $correlationId): void
    {
        $this->ip = $request->ip();
        preg_match('/^.{0,255}/us', (string) \UConverter::transcode($request->userAgent(), 'UTF-8', 'UTF-8'), $userAgent);
        $this->userAgent = $userAgent[0] ?? '';
        $this->correlationId = $correlationId;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function log(?int $userId, string $action, ?string $targetType, ?string $targetId, array $metadata = []): void
    {
        $metadata += $this->correlationId === null ? ['source' => PHP_SAPI] : ['correlation_id' => $this->correlationId];
        $this->db->execute(
            'INSERT INTO audit_logs(user_id, action, target_type, target_id, metadata_json, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $userId,
                $action,
                $targetType,
                $targetId,
                json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                $this->ip,
                $this->userAgent,
                gmdate('c'),
            ]
        );
    }
}
