<?php

declare(strict_types=1);

namespace UrbanPower\Middleware;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;
use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Config\Rbac;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;

/**
 * JWT authentication, AdminSession revocation, and RBAC middleware.
 */
final class AuthMiddleware
{
    public static function signToken(array $user, ?string $jti = null): array
    {
        $tokenId = $jti ?? self::uuidV4();
        $now = time();
        $ttl = self::parseDurationSeconds(Env::jwtExpiresIn());

        $payload = [
            'id' => $user['id'] ?? (string) ($user['_id'] ?? ''),
            'role' => $user['role'] ?? 'CUSTOMER',
            'adminRole' => Rbac::getEffectiveAdminRole($user),
            'email' => $user['email'] ?? null,
            'phone' => $user['phone'] ?? null,
            'jti' => $tokenId,
            'iat' => $now,
            'exp' => $now + $ttl,
        ];

        return [
            'jti' => $tokenId,
            'expiresInSeconds' => $ttl,
            'token' => JWT::encode($payload, Env::jwtSecret(), 'HS256'),
        ];
    }

    public static function authenticate(): callable
    {
        return static function (Request $request, callable $next): Response {
            $authHeader = $request->header('authorization', '');
            if ($authHeader === null || !str_starts_with($authHeader, 'Bearer ')) {
                return Response::error('Authentication required', 401);
            }

            $token = trim(substr($authHeader, 7));
            if ($token === '') {
                return Response::error('Authentication required', 401);
            }

            try {
                $decoded = (array) JWT::decode($token, new Key(Env::jwtSecret(), 'HS256'));
            } catch (Throwable) {
                return Response::error('Invalid or expired session token', 401);
            }

            $userId = (string) ($decoded['id'] ?? '');
            $role = (string) ($decoded['role'] ?? '');
            $jti = isset($decoded['jti']) ? (string) $decoded['jti'] : null;

            if ($userId === '') {
                return Response::error('Invalid or expired session token', 401);
            }

            if ($jti !== null && $jti !== '' && $role === 'ADMIN') {
                $session = MongoConnection::collection('AdminSession')->findOne(['tokenId' => $jti]);
                if ($session !== null) {
                    $normalizedSession = MongoConnection::normalizeDocument($session);
                    $revoked = !empty($normalizedSession['revokedAt']);
                    $expired = isset($normalizedSession['expiresAt'])
                        && strtotime((string) $normalizedSession['expiresAt']) < time();
                    if ($revoked || $expired) {
                        return Response::error('Admin session expired or revoked. Please login again.', 401);
                    }
                }
            }

            $userDoc = MongoConnection::collection('User')->findOne(['_id' => $userId]);
            if ($userDoc === null) {
                return Response::error('User account not found', 401);
            }

            $user = MongoConnection::normalizeDocument($userDoc);
            if (!empty($user['isBlocked'])) {
                return Response::error('Your account has been suspended. Contact support.', 403);
            }

            $providerDoc = MongoConnection::collection('ServiceProviderProfile')->findOne(['userId' => $userId]);
            $user['providerProfile'] = $providerDoc !== null
                ? MongoConnection::normalizeDocument($providerDoc)
                : null;

            unset($user['passwordHash'], $user['failedLoginAttempts'], $user['lockedUntil']);

            $user['effectiveAdminRole'] = Rbac::getEffectiveAdminRole($user);
            $user['effectivePermissions'] = Rbac::resolveAdminPermissions($user);

            $request->user = $user;
            $request->tokenJti = $jti;

            return $next($request);
        };
    }

    public static function optionalAuth(): callable
    {
        return static function (Request $request, callable $next): Response {
            $authHeader = $request->header('authorization', '');
            if ($authHeader === null || !str_starts_with($authHeader, 'Bearer ')) {
                return $next($request);
            }
            $auth = self::authenticate();
            return $auth($request, $next);
        };
    }

    public static function requireRole(string ...$roles): callable
    {
        return static function (Request $request, callable $next) use ($roles): Response {
            if ($request->user === null) {
                return Response::error('Authentication required', 401);
            }
            if (!in_array($request->user['role'] ?? '', $roles, true)) {
                return Response::error('Access denied. Required role: ' . implode(' or ', $roles), 403);
            }
            return $next($request);
        };
    }

    public static function requirePermission(string $permission): callable
    {
        return static function (Request $request, callable $next) use ($permission): Response {
            if ($request->user === null) {
                return Response::error('Authentication required', 401);
            }
            if (($request->user['role'] ?? '') !== 'ADMIN' || !Rbac::hasPermission($request->user, $permission)) {
                return Response::error("Permission denied. Missing capability: {$permission}", 403);
            }
            return $next($request);
        };
    }

    public static function parseDurationSeconds(string $spec): int
    {
        $trimmed = trim($spec);
        if (preg_match('/^(\d+)\s*([smhd])$/i', $trimmed, $m) === 1) {
            $num = (int) $m[1];
            return match (strtolower($m[2])) {
                's' => $num,
                'm' => $num * 60,
                'h' => $num * 3600,
                'd' => $num * 86400,
                default => 7 * 86400,
            };
        }
        if (is_numeric($trimmed)) {
            return max(60, (int) $trimmed);
        }
        return 7 * 86400;
    }

    private static function uuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
