<?php

declare(strict_types=1);

namespace UrbanPower\Services;

use Throwable;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\Request;

/**
 * AuditLog writer preserving existing MongoDB AuditLog document structure.
 */
final class AuditService
{
    public static function record(
        string $action,
        string $entityType,
        ?string $entityId = null,
        array|string $details = [],
        ?Request $request = null,
        ?array $actor = null
    ): void {
        try {
            $user = $actor ?? $request?->user;
            $actorRole = $user['effectiveAdminRole'] ?? $user['role'] ?? 'SYSTEM';
            $detailsJson = is_string($details)
                ? $details
                : (json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');

            MongoConnection::collection('AuditLog')->insertOne([
                '_id' => MongoConnection::generateId(),
                'actorId' => $user['id'] ?? null,
                'actorName' => $user['name'] ?? 'System',
                'actorRole' => $actorRole,
                'action' => $action,
                'entityType' => $entityType,
                'entityId' => $entityId,
                'details' => $detailsJson,
                'ipAddress' => $request?->ip(),
                'createdAt' => MongoConnection::utcNow(),
            ]);
        } catch (Throwable $e) {
            error_log('[AuditLog Error] ' . $e->getMessage());
        }
    }
}
