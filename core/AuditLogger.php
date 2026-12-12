<?php
/**
 * HARSHVIK AI - Audit Logger
 */

declare(strict_types=1);

class AuditLogger
{
    public static function log(
        ?int $actorUserId,
        string $actorRole,
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        array $details = []
    ): void {
        try {
            Database::execute(
                'INSERT INTO audit_logs (actor_user_id, actor_role, action, target_type, target_id, details_json, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $actorUserId,
                    $actorRole,
                    $action,
                    $targetType,
                    $targetId,
                    empty($details) ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
                    Security::getClientIp(),
                ]
            );
        } catch (Throwable $e) {
            // Do not crash primary flow if audit table is unavailable
            error_log('AuditLogger error: ' . $e->getMessage());
        }
    }
}
