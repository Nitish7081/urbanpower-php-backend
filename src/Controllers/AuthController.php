<?php

declare(strict_types=1);

namespace UrbanPower\Controllers;

use MongoDB\BSON\UTCDateTime;
use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Config\Rbac;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Middleware\AuthMiddleware;
use UrbanPower\Middleware\CsrfMiddleware;
use UrbanPower\Services\AuditService;
use UrbanPower\Services\SmsService;

/**
 * Authentication, OTP, Session, and Profile controller.
 * Preserves exact Node.js /api/auth/* response shapes and MongoDB document structures.
 */
final class AuthController
{
    public static function csrfToken(Request $req): Response
    {
        $res = Response::json(['csrfToken' => '']);
        $issued = CsrfMiddleware::issueCsrfToken($res);
        $token = $issued['token'];

        $final = Response::json(['csrfToken' => $token]);
        $final->withCookie('up_csrf', $token, 86400, '/', false, Env::isProduction(), 'Lax');
        return $final;
    }

    public static function register(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'name' => 'required|string|min:2',
            'email' => 'required|email',
            'phone' => 'optional|phone_in',
            'password' => 'required|string|min:6',
            'city' => 'optional|string|min:2',
        ]);

        $normalizedEmail = strtolower(trim((string) $v['email']));
        $phone = isset($v['phone']) && trim((string) $v['phone']) !== '' ? trim((string) $v['phone']) : null;
        $usersCol = MongoConnection::collection('User');

        if ($usersCol->findOne(['email' => $normalizedEmail]) !== null) {
            throw new HttpException('An account with this email already exists', 409);
        }
        if ($phone !== null && $usersCol->findOne(['phone' => $phone]) !== null) {
            throw new HttpException('An account with this mobile number already exists', 409);
        }

        $now = MongoConnection::utcNow();
        $id = MongoConnection::generateId();
        $passwordHash = password_hash((string) $v['password'], PASSWORD_BCRYPT, ['cost' => 10]);

        $doc = [
            '_id' => $id,
            'name' => trim((string) $v['name']),
            'email' => $normalizedEmail,
            'phone' => $phone,
            'passwordHash' => $passwordHash,
            'role' => 'CUSTOMER',
            'adminRole' => null,
            'permissions' => '[]',
            'avatar' => null,
            'city' => isset($v['city']) && trim((string) $v['city']) !== '' ? trim((string) $v['city']) : 'Delhi NCR',
            'isPhoneVerified' => false,
            'isBlocked' => false,
            'lastLoginAt' => null,
            'failedLoginAttempts' => 0,
            'lockedUntil' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];

        $usersCol->insertOne($doc);
        $user = MongoConnection::normalizeDocument($doc);
        $signed = AuthMiddleware::signToken($user);

        return Response::json([
            'token' => $signed['token'],
            'user' => self::sanitizeUser($user),
        ], 201);
    }

    public static function login(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'identifier' => 'required|string|min:3',
            'password' => 'required|string|min:1',
        ]);

        $identifier = trim((string) $v['identifier']);
        $isEmail = str_contains($identifier, '@');
        $filter = $isEmail ? ['email' => strtolower($identifier)] : ['phone' => $identifier];

        $usersCol = MongoConnection::collection('User');
        $userDoc = $usersCol->findOne($filter);

        if ($userDoc === null) {
            throw new HttpException('Invalid credentials', 401);
        }

        $user = MongoConnection::normalizeDocument($userDoc);
        if (empty($user['passwordHash'])) {
            throw new HttpException('Invalid credentials', 401);
        }
        if (!empty($user['isBlocked'])) {
            throw new HttpException('Account suspended. Please contact support.', 403);
        }

        if (!empty($user['lockedUntil'])) {
            $lockedTs = strtotime((string) $user['lockedUntil']);
            if ($lockedTs !== false && $lockedTs > time()) {
                $mins = (int) ceil(($lockedTs - time()) / 60);
                throw new HttpException(
                    "Account temporarily locked due to repeated failed attempts. Try again in {$mins} minute(s).",
                    429
                );
            }
        }

        if (!password_verify((string) $v['password'], (string) $user['passwordHash'])) {
            $nextAttempts = ((int) ($user['failedLoginAttempts'] ?? 0)) + 1;
            $shouldLock = $nextAttempts >= 5;
            $lockedUntil = $shouldLock
                ? new UTCDateTime((time() + 15 * 60) * 1000)
                : null;

            $usersCol->updateOne(
                ['_id' => $user['id']],
                [
                    '$set' => [
                        'failedLoginAttempts' => $nextAttempts,
                        'lockedUntil' => $lockedUntil,
                        'updatedAt' => MongoConnection::utcNow(),
                    ],
                ]
            );

            if (($user['role'] ?? '') === 'ADMIN') {
                AuditService::record(
                    $shouldLock ? 'ADMIN_LOGIN_LOCKED' : 'ADMIN_LOGIN_FAILED',
                    'User',
                    $user['id'],
                    ['attempts' => $nextAttempts],
                    $req,
                    $user
                );
            }

            throw new HttpException('Invalid credentials', 401);
        }

        $now = MongoConnection::utcNow();
        $usersCol->updateOne(
            ['_id' => $user['id']],
            [
                '$set' => [
                    'failedLoginAttempts' => 0,
                    'lockedUntil' => null,
                    'lastLoginAt' => $now,
                    'updatedAt' => $now,
                ],
            ]
        );

        $updatedDoc = $usersCol->findOne(['_id' => $user['id']]);
        $updatedUser = MongoConnection::normalizeDocument($updatedDoc);
        $providerDoc = MongoConnection::collection('ServiceProviderProfile')->findOne(['userId' => $user['id']]);
        $updatedUser['providerProfile'] = $providerDoc !== null
            ? MongoConnection::normalizeDocument($providerDoc)
            : null;

        $signed = AuthMiddleware::signToken($updatedUser);

        if (($updatedUser['role'] ?? '') === 'ADMIN') {
            MongoConnection::collection('AdminSession')->insertOne([
                '_id' => MongoConnection::generateId(),
                'userId' => $updatedUser['id'],
                'tokenId' => $signed['jti'],
                'ipAddress' => $req->ip(),
                'userAgent' => substr((string) ($req->header('user-agent', '') ?? ''), 0, 240),
                'expiresAt' => new UTCDateTime((time() + 7 * 86400) * 1000),
                'revokedAt' => null,
                'createdAt' => $now,
            ]);

            AuditService::record(
                'ADMIN_LOGIN_SUCCESS',
                'AdminSession',
                $signed['jti'],
                ['adminRole' => Rbac::getEffectiveAdminRole($updatedUser)],
                $req,
                $updatedUser
            );
        }

        return Response::json([
            'token' => $signed['token'],
            'user' => self::sanitizeUser($updatedUser),
        ]);
    }

    public static function logout(Request $req): Response
    {
        if ($req->tokenJti !== null && ($req->user['role'] ?? '') === 'ADMIN') {
            MongoConnection::collection('AdminSession')->updateMany(
                ['tokenId' => $req->tokenJti, 'userId' => $req->user['id']],
                ['$set' => ['revokedAt' => MongoConnection::utcNow()]]
            );

            AuditService::record(
                'ADMIN_LOGOUT',
                'AdminSession',
                $req->tokenJti,
                [],
                $req,
                $req->user
            );
        }

        return Response::json(['success' => true]);
    }

    public static function sendOtp(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'phone' => 'required|phone_in',
            'purpose' => 'optional|in:LOGIN,SIGNUP',
        ]);

        $phone = trim((string) $v['phone']);
        $purpose = isset($v['purpose']) && $v['purpose'] !== '' ? (string) $v['purpose'] : 'LOGIN';
        $code = (string) random_int(100000, 999999);
        $now = MongoConnection::utcNow();
        $expiresAt = new UTCDateTime((time() + 300) * 1000);

        SmsService::sendOtpSms($phone, $code, $purpose);

        $otpCol = MongoConnection::collection('OtpCode');
        $otpCol->updateMany(
            ['phone' => $phone, 'consumed' => false],
            ['$set' => ['consumed' => true]]
        );
        $otpCol->insertOne([
            '_id' => MongoConnection::generateId(),
            'phone' => $phone,
            'code' => $code,
            'purpose' => $purpose,
            'expiresAt' => $expiresAt,
            'consumed' => false,
            'createdAt' => $now,
        ]);

        $existingUser = MongoConnection::collection('User')->findOne(
            ['phone' => $phone],
            ['projection' => ['_id' => 1, 'name' => 1]]
        );

        $payload = [
            'message' => "OTP sent to +91 {$phone}",
            'isNewUser' => $existingUser === null,
            'expiresInSeconds' => 300,
        ];

        if (Env::sandboxOtp()) {
            $payload['devOtp'] = $code;
        }

        return Response::json($payload);
    }

    public static function verifyOtp(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'phone' => 'required|phone_in',
            'code' => 'required|string|min:6|max:6',
            'name' => 'optional|string|min:2',
            'city' => 'optional|string|min:2',
        ]);

        $phone = trim((string) $v['phone']);
        $code = trim((string) $v['code']);

        $otpCol = MongoConnection::collection('OtpCode');
        $otpDoc = $otpCol->findOne(
            ['phone' => $phone, 'code' => $code, 'consumed' => false],
            ['sort' => ['createdAt' => -1]]
        );

        if ($otpDoc === null) {
            throw new HttpException('Invalid or expired OTP', 400);
        }

        $otp = MongoConnection::normalizeDocument($otpDoc);
        $expiresTs = strtotime((string) ($otp['expiresAt'] ?? ''));
        if ($expiresTs === false || $expiresTs < time()) {
            throw new HttpException('Invalid or expired OTP', 400);
        }

        $otpCol->updateOne(
            ['_id' => $otp['id']],
            ['$set' => ['consumed' => true]]
        );

        $usersCol = MongoConnection::collection('User');
        $userDoc = $usersCol->findOne(['phone' => $phone]);
        $now = MongoConnection::utcNow();

        if ($userDoc === null) {
            $id = MongoConnection::generateId();
            $newDoc = [
                '_id' => $id,
                'name' => isset($v['name']) && trim((string) $v['name']) !== ''
                    ? trim((string) $v['name'])
                    : 'User ' . substr($phone, -4),
                'email' => null,
                'phone' => $phone,
                'passwordHash' => null,
                'role' => 'CUSTOMER',
                'adminRole' => null,
                'permissions' => '[]',
                'avatar' => null,
                'city' => isset($v['city']) && trim((string) $v['city']) !== ''
                    ? trim((string) $v['city'])
                    : 'Delhi NCR',
                'isPhoneVerified' => true,
                'isBlocked' => false,
                'lastLoginAt' => $now,
                'failedLoginAttempts' => 0,
                'lockedUntil' => null,
                'createdAt' => $now,
                'updatedAt' => $now,
            ];
            $usersCol->insertOne($newDoc);
            $user = MongoConnection::normalizeDocument($newDoc);
            $user['providerProfile'] = null;
        } else {
            $user = MongoConnection::normalizeDocument($userDoc);
            if (!empty($user['isBlocked'])) {
                throw new HttpException('Account suspended. Contact support.', 403);
            }
            $usersCol->updateOne(
                ['_id' => $user['id']],
                [
                    '$set' => [
                        'isPhoneVerified' => true,
                        'lastLoginAt' => $now,
                        'updatedAt' => $now,
                    ],
                ]
            );
            $refreshed = $usersCol->findOne(['_id' => $user['id']]);
            $user = MongoConnection::normalizeDocument($refreshed);
            $providerDoc = MongoConnection::collection('ServiceProviderProfile')->findOne(['userId' => $user['id']]);
            $user['providerProfile'] = $providerDoc !== null
                ? MongoConnection::normalizeDocument($providerDoc)
                : null;
        }

        $signed = AuthMiddleware::signToken($user);

        return Response::json([
            'token' => $signed['token'],
            'user' => self::sanitizeUser($user),
        ]);
    }

    public static function me(Request $req): Response
    {
        $cursor = MongoConnection::collection('Address')->find(
            ['userId' => $req->user['id']],
            ['sort' => ['isDefault' => -1, 'createdAt' => -1]]
        );

        $addresses = [];
        foreach ($cursor as $doc) {
            $addresses[] = MongoConnection::normalizeDocument($doc);
        }

        return Response::json([
            'user' => $req->user,
            'addresses' => $addresses,
        ]);
    }

    public static function updateProfile(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'name' => 'optional|string|min:2',
            'city' => 'optional|string|min:2',
            'email' => 'optional|email',
        ]);

        $updates = ['updatedAt' => MongoConnection::utcNow()];
        if (isset($v['name']) && trim((string) $v['name']) !== '') {
            $updates['name'] = trim((string) $v['name']);
        }
        if (isset($v['city']) && trim((string) $v['city']) !== '') {
            $updates['city'] = trim((string) $v['city']);
        }
        if (isset($v['email']) && trim((string) $v['email']) !== '') {
            $normalizedEmail = strtolower(trim((string) $v['email']));
            $existing = MongoConnection::collection('User')->findOne([
                'email' => $normalizedEmail,
                '_id' => ['$ne' => $req->user['id']],
            ]);
            if ($existing !== null) {
                throw new HttpException('An account with this email already exists', 409);
            }
            $updates['email'] = $normalizedEmail;
        }

        $usersCol = MongoConnection::collection('User');
        $usersCol->updateOne(['_id' => $req->user['id']], ['$set' => $updates]);

        $updatedDoc = $usersCol->findOne(['_id' => $req->user['id']]);
        $updated = MongoConnection::normalizeDocument($updatedDoc);
        $providerDoc = MongoConnection::collection('ServiceProviderProfile')->findOne(['userId' => $req->user['id']]);
        $updated['providerProfile'] = $providerDoc !== null
            ? MongoConnection::normalizeDocument($providerDoc)
            : null;

        return Response::json(['user' => self::sanitizeUser($updated)]);
    }

    public static function sanitizeUser(array $user): array
    {
        unset($user['passwordHash'], $user['failedLoginAttempts'], $user['lockedUntil']);
        $user['effectiveAdminRole'] = Rbac::getEffectiveAdminRole($user);
        $user['effectivePermissions'] = Rbac::resolveAdminPermissions($user);
        return $user;
    }
}
