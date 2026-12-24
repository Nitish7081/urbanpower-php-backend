<?php

declare(strict_types=1);

namespace UrbanPower\Controllers;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Middleware\AuthMiddleware;
use UrbanPower\Services\MongoHelpers;

/**
 * Service Provider registration, dashboard, profile, and job workflow controller.
 * Mirrors backend/src/routes/provider.js.
 */
final class ProviderController
{
    public static function register(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'name' => 'optional|string|min:2',
            'email' => 'optional|email',
            'phone' => 'optional|phone_in',
            'password' => 'optional|string|min:6',
            'businessName' => 'required|string|min:2',
            'bio' => 'required|string|min:10',
            'experienceYears' => 'optional|int|min:0|max:50',
            'city' => 'optional|string|min:2',
            'serviceAreas' => 'optional|array',
            'categoryIds' => 'required|array',
            'idDocumentType' => 'optional|string',
            'idDocumentNumber' => 'required|string|min:4',
            'upiOrBank' => 'required|string|min:4',
        ]);

        if ($v['categoryIds'] === []) {
            throw new HttpException('Select at least one service category', 400);
        }

        $city = !empty($v['city']) ? trim((string) $v['city']) : 'Delhi NCR';
        $serviceAreas = !empty($v['serviceAreas']) ? $v['serviceAreas'] : ['Delhi NCR'];
        $usersCol = MongoConnection::collection('User');
        $now = MongoConnection::utcNow();
        $user = $req->user;

        if ($user === null) {
            if (empty($v['name']) || empty($v['email']) || empty($v['phone']) || empty($v['password'])) {
                throw new HttpException('Name, email, phone, and password are required for new registration', 400);
            }
            $normalizedEmail = strtolower(trim((string) $v['email']));
            $phone = trim((string) $v['phone']);
            $existing = $usersCol->findOne(['$or' => [['email' => $normalizedEmail], ['phone' => $phone]]]);
            if ($existing !== null) {
                throw new HttpException('An account with this email or phone already exists. Login first to apply.', 409);
            }

            $userId = MongoConnection::generateId();
            $userDoc = [
                '_id' => $userId,
                'name' => trim((string) $v['name']),
                'email' => $normalizedEmail,
                'phone' => $phone,
                'passwordHash' => password_hash((string) $v['password'], PASSWORD_BCRYPT, ['cost' => 10]),
                'role' => 'PROVIDER',
                'adminRole' => null,
                'permissions' => '[]',
                'avatar' => null,
                'city' => $city,
                'isPhoneVerified' => false,
                'isBlocked' => false,
                'lastLoginAt' => null,
                'failedLoginAttempts' => 0,
                'lockedUntil' => null,
                'createdAt' => $now,
                'updatedAt' => $now,
            ];
            $usersCol->insertOne($userDoc);
            $user = MongoConnection::normalizeDocument($userDoc);
        } else {
            if (($user['role'] ?? '') === 'ADMIN') {
                throw new HttpException('Admin account cannot register as a provider', 400);
            }
            if (MongoHelpers::findOne('ServiceProviderProfile', ['userId' => $user['id']]) !== null) {
                throw new HttpException('Provider profile already exists for this account', 409);
            }
            $usersCol->updateOne(
                ['_id' => $user['id']],
                ['$set' => ['role' => 'PROVIDER', 'city' => $city, 'updatedAt' => $now]]
            );
            $user['role'] = 'PROVIDER';
            $user['city'] = $city;
        }

        $profileDoc = [
            '_id' => MongoConnection::generateId(),
            'userId' => $user['id'],
            'businessName' => trim((string) $v['businessName']),
            'bio' => trim((string) $v['bio']),
            'experienceYears' => isset($v['experienceYears']) ? (int) $v['experienceYears'] : 2,
            'city' => $city,
            'serviceAreas' => json_encode($serviceAreas, JSON_UNESCAPED_SLASHES),
            'categoryIds' => json_encode($v['categoryIds'], JSON_UNESCAPED_SLASHES),
            'idDocumentType' => !empty($v['idDocumentType']) ? trim((string) $v['idDocumentType']) : 'Aadhaar',
            'idDocumentNumber' => trim((string) $v['idDocumentNumber']),
            'upiOrBank' => trim((string) $v['upiOrBank']),
            'isApproved' => false,
            'isAvailable' => true,
            'rating' => 4.8,
            'totalJobs' => 0,
            'totalEarnings' => 0.0,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('ServiceProviderProfile')->insertOne($profileDoc);
        $profile = MongoConnection::normalizeDocument($profileDoc);

        $fullUser = AuthController::sanitizeUser($user);
        $fullUser['providerProfile'] = $profile;
        $signed = AuthMiddleware::signToken($fullUser);

        return Response::json([
            'token' => $signed['token'],
            'user' => $fullUser,
            'profile' => $profile,
        ], 201);
    }

    public static function dashboard(Request $req): Response
    {
        $profile = MongoHelpers::findOne('ServiceProviderProfile', ['userId' => $req->user['id']]);
        if ($profile === null) {
            throw new HttpException('Provider profile not found', 404);
        }

        $myCategoryIds = MongoHelpers::safeJsonParse($profile['categoryIds'] ?? '[]', []);
        $assignedRaw = MongoHelpers::findAll('Booking', ['providerId' => $req->user['id']], ['sort' => ['createdAt' => -1]]);
        $assignedJobs = BookingController::enrichBookings($assignedRaw);

        $openRequests = self::findOpenRequestsForCategories($myCategoryIds);

        $completedJobs = array_filter($assignedJobs, static fn ($b) => ($b['status'] ?? '') === 'COMPLETED');
        $activeJobs = array_filter($assignedJobs, static fn ($b) => in_array($b['status'] ?? '', ['ASSIGNED', 'ON_THE_WAY', 'IN_PROGRESS', 'CONFIRMED'], true));

        $computedEarnings = 0.0;
        foreach ($completedJobs as $b) {
            $computedEarnings += round(((float) ($b['totalAmount'] ?? 0)) * 0.85, 2);
        }

        $recentJobs = array_map(static function (array $b): array {
            unset($b['completionOtp']);
            $b['address'] = MongoHelpers::safeJsonParse($b['addressSnapshot'] ?? '{}', []);
            return $b;
        }, array_slice($assignedJobs, 0, 5));

        return Response::json([
            'profile' => array_merge($profile, [
                'serviceAreas' => MongoHelpers::safeJsonParse($profile['serviceAreas'] ?? '[]', []),
                'categoryIds' => $myCategoryIds,
            ]),
            'stats' => [
                'totalEarnings' => max((float) ($profile['totalEarnings'] ?? 0), $computedEarnings),
                'completedJobsCount' => count($completedJobs),
                'activeJobsCount' => count($activeJobs),
                'newRequestsCount' => count($openRequests),
                'rating' => $profile['rating'] ?? 4.8,
            ],
            'recentJobs' => $recentJobs,
        ]);
    }

    public static function updateProfile(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'businessName' => 'optional|string|min:2',
            'bio' => 'optional|string|min:10',
            'experienceYears' => 'optional|int|min:0|max:50',
            'city' => 'optional|string|min:2',
            'serviceAreas' => 'optional|array',
            'categoryIds' => 'optional|array',
            'upiOrBank' => 'optional|string|min:4',
            'isAvailable' => 'optional|boolean',
        ]);

        $updates = ['updatedAt' => MongoConnection::utcNow()];
        foreach (['businessName', 'bio', 'city', 'upiOrBank'] as $f) {
            if (isset($v[$f])) {
                $updates[$f] = trim((string) $v[$f]);
            }
        }
        if (isset($v['experienceYears'])) {
            $updates['experienceYears'] = (int) $v['experienceYears'];
        }
        if (array_key_exists('isAvailable', $v)) {
            $updates['isAvailable'] = (bool) $v['isAvailable'];
        }
        if (isset($v['serviceAreas'])) {
            $updates['serviceAreas'] = json_encode($v['serviceAreas'], JSON_UNESCAPED_SLASHES);
        }
        if (isset($v['categoryIds'])) {
            $updates['categoryIds'] = json_encode($v['categoryIds'], JSON_UNESCAPED_SLASHES);
        }

        MongoConnection::collection('ServiceProviderProfile')->updateOne(
            ['userId' => $req->user['id']],
            ['$set' => $updates]
        );

        $profile = MongoHelpers::findOne('ServiceProviderProfile', ['userId' => $req->user['id']]);
        if ($profile === null) {
            throw new HttpException('Provider profile not found', 404);
        }

        return Response::json([
            'profile' => array_merge($profile, [
                'serviceAreas' => MongoHelpers::safeJsonParse($profile['serviceAreas'] ?? '[]', []),
                'categoryIds' => MongoHelpers::safeJsonParse($profile['categoryIds'] ?? '[]', []),
            ]),
        ]);
    }

    public static function jobs(Request $req): Response
    {
        $profile = MongoHelpers::findOne('ServiceProviderProfile', ['userId' => $req->user['id']]);
        $myCategoryIds = MongoHelpers::safeJsonParse($profile['categoryIds'] ?? '[]', []);

        $openRequests = !empty($profile['isApproved'])
            ? self::findOpenRequestsForCategories($myCategoryIds)
            : [];

        $myJobsRaw = MongoHelpers::findAll('Booking', ['providerId' => $req->user['id']], ['sort' => ['createdAt' => -1]]);
        $myJobs = BookingController::enrichBookings($myJobsRaw);

        $clean = static function (array $b): array {
            unset($b['completionOtp']);
            $b['address'] = MongoHelpers::safeJsonParse($b['addressSnapshot'] ?? '{}', []);
            return $b;
        };

        return Response::json([
            'openRequests' => array_map($clean, $openRequests),
            'myJobs' => array_map($clean, $myJobs),
        ]);
    }

    public static function acceptJob(Request $req): Response
    {
        $profile = MongoHelpers::findOne('ServiceProviderProfile', ['userId' => $req->user['id']]);
        if (empty($profile['isApproved'])) {
            throw new HttpException('Your provider account is pending admin verification', 403);
        }

        $id = (string) $req->param('id', '');
        $booking = MongoHelpers::findOne('Booking', ['_id' => $id]);
        if ($booking === null) {
            throw new HttpException('Booking not found', 404);
        }
        if (!empty($booking['providerId']) && $booking['providerId'] !== $req->user['id']) {
            throw new HttpException('Job already claimed by another partner', 409);
        }

        $now = MongoConnection::utcNow();
        MongoConnection::collection('Booking')->updateOne(
            ['_id' => $id],
            ['$set' => ['providerId' => $req->user['id'], 'status' => 'ASSIGNED', 'updatedAt' => $now]]
        );

        MongoConnection::collection('Notification')->insertOne([
            '_id' => MongoConnection::generateId(),
            'userId' => $booking['customerId'],
            'audience' => 'USER',
            'title' => 'Partner Assigned #' . $booking['bookingNumber'],
            'message' => "{$req->user['name']} ({$profile['businessName']}) accepted your booking for {$booking['scheduledDate']}.",
            'type' => 'BOOKING',
            'isRead' => false,
            'createdAt' => $now,
        ]);

        return Response::json(['booking' => MongoHelpers::findOne('Booking', ['_id' => $id])]);
    }

    public static function rejectJob(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $booking = MongoHelpers::findOne('Booking', ['_id' => $id, 'providerId' => $req->user['id']]);
        if ($booking === null) {
            throw new HttpException('Assigned job not found', 404);
        }
        if (in_array($booking['status'] ?? '', ['IN_PROGRESS', 'COMPLETED'], true)) {
            throw new HttpException('Cannot reject job already in progress or completed', 400);
        }

        MongoConnection::collection('Booking')->updateOne(
            ['_id' => $id],
            ['$set' => ['providerId' => null, 'status' => 'CONFIRMED', 'updatedAt' => MongoConnection::utcNow()]]
        );

        return Response::json(['booking' => MongoHelpers::findOne('Booking', ['_id' => $id])]);
    }

    public static function updateJobStatus(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $body = $req->body();
        $status = (string) ($body['status'] ?? '');
        $otp = isset($body['otp']) ? trim((string) $body['otp']) : '';

        $allowed = ['ON_THE_WAY', 'IN_PROGRESS', 'COMPLETED'];
        if (!in_array($status, $allowed, true)) {
            throw new HttpException('Invalid status. Allowed: ' . implode(', ', $allowed), 400);
        }

        $booking = MongoHelpers::findOne('Booking', ['_id' => $id, 'providerId' => $req->user['id']]);
        if ($booking === null) {
            throw new HttpException('Job not found for your account', 404);
        }

        if ($status === 'COMPLETED') {
            if ($otp === '' || $otp !== (string) ($booking['completionOtp'] ?? '')) {
                throw new HttpException('Invalid Customer Completion OTP. Ask customer for their 4-digit OTP.', 400);
            }
        }

        $now = MongoConnection::utcNow();
        $updates = ['status' => $status, 'updatedAt' => $now];
        if ($status === 'COMPLETED' && ($booking['paymentMethod'] ?? '') === 'COD') {
            $updates['paymentStatus'] = 'PAID';
            MongoConnection::collection('Payment')->updateMany(
                ['bookingId' => $booking['id']],
                ['$set' => ['status' => 'PAID', 'updatedAt' => $now]]
            );
        }

        MongoConnection::collection('Booking')->updateOne(['_id' => $booking['id']], ['$set' => $updates]);

        if ($status === 'COMPLETED') {
            $providerShare = round(((float) ($booking['totalAmount'] ?? 0)) * 0.85, 2);
            MongoConnection::collection('ServiceProviderProfile')->updateOne(
                ['userId' => $req->user['id']],
                [
                    '$inc' => ['totalJobs' => 1, 'totalEarnings' => $providerShare],
                    '$set' => ['updatedAt' => $now],
                ]
            );
        }

        $prettyStatus = str_replace('_', ' ', $status);
        MongoConnection::collection('Notification')->insertOne([
            '_id' => MongoConnection::generateId(),
            'userId' => $booking['customerId'],
            'audience' => 'USER',
            'title' => "Booking #{$booking['bookingNumber']} {$prettyStatus}",
            'message' => $status === 'COMPLETED'
                ? 'Service completed via OTP verification! Please rate your experience.'
                : "Your partner updated job status to {$prettyStatus}.",
            'type' => 'BOOKING',
            'isRead' => false,
            'createdAt' => $now,
        ]);

        return Response::json(['booking' => MongoHelpers::findOne('Booking', ['_id' => $booking['id']])]);
    }

    private static function findOpenRequestsForCategories(array $categoryIds): array
    {
        $filter = array_merge(
            MongoHelpers::unsetOrNull('providerId'),
            ['status' => 'CONFIRMED']
        );
        $raw = MongoHelpers::findAll('Booking', $filter, ['sort' => ['createdAt' => -1]]);
        $enriched = BookingController::enrichBookings($raw);

        if ($categoryIds === []) {
            return $enriched;
        }

        return array_values(array_filter($enriched, static function (array $b) use ($categoryIds): bool {
            foreach ($b['items'] ?? [] as $item) {
                $catId = $item['service']['categoryId'] ?? null;
                if ($catId !== null && in_array($catId, $categoryIds, true)) {
                    return true;
                }
            }
            return false;
        }));
    }
}
