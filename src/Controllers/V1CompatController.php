<?php

declare(strict_types=1);

namespace UrbanPower\Controllers;

use MongoDB\BSON\UTCDateTime;
use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Middleware\AuthMiddleware;
use UrbanPower\Services\MongoHelpers;
use UrbanPower\Services\RazorpayService;
use UrbanPower\Services\SmsService;

/**
 * Android App (com.urbanpower.app) /api/v1 compatibility controller.
 * Mirrors backend/src/routes/v1Compat.js (snake_case payloads & `detail` error key).
 */
final class V1CompatController
{
    public static function sendOtp(Request $req): Response
    {
        $rawPhone = (string) ($req->body('phone') ?? '');
        $digits = preg_replace('/\D+/', '', $rawPhone) ?? '';
        $phone = strlen($digits) > 10 ? substr($digits, -10) : $digits;
        if (!preg_match('/^[6-9]\d{9}$/', $phone)) {
            return Response::json(['detail' => 'Enter a valid 10-digit Indian mobile number'], 400);
        }

        $code = (string) random_int(100000, 999999);
        SmsService::sendOtpSms($phone, $code, 'LOGIN');

        $otpCol = MongoConnection::collection('OtpCode');
        $otpCol->updateMany(['phone' => $phone, 'consumed' => false], ['$set' => ['consumed' => true]]);
        $otpCol->insertOne([
            '_id' => MongoConnection::generateId(),
            'phone' => $phone,
            'code' => $code,
            'purpose' => 'LOGIN',
            'expiresAt' => new UTCDateTime((time() + 300) * 1000),
            'consumed' => false,
            'createdAt' => MongoConnection::utcNow(),
        ]);

        $payload = [
            'message' => "OTP sent to +91 {$phone}",
            'expires_in' => 300,
        ];
        if (Env::sandboxOtp()) {
            $payload['dev_otp'] = $code;
        }
        return Response::json($payload);
    }

    public static function verifyOtp(Request $req): Response
    {
        $rawPhone = (string) ($req->body('phone') ?? '');
        $digits = preg_replace('/\D+/', '', $rawPhone) ?? '';
        $phone = strlen($digits) > 10 ? substr($digits, -10) : $digits;
        $code = trim((string) ($req->body('otp') ?? $req->body('code') ?? ''));

        $otp = MongoHelpers::findOne(
            'OtpCode',
            ['phone' => $phone, 'code' => $code, 'consumed' => false],
            ['sort' => ['createdAt' => -1]]
        );
        if ($otp === null || strtotime((string) ($otp['expiresAt'] ?? '')) < time()) {
            return Response::json(['detail' => 'Invalid or expired OTP'], 400);
        }

        MongoConnection::collection('OtpCode')->updateOne(['_id' => $otp['id']], ['$set' => ['consumed' => true]]);

        $usersCol = MongoConnection::collection('User');
        $user = MongoHelpers::findOne('User', ['phone' => $phone]);
        $now = MongoConnection::utcNow();

        if ($user === null) {
            $doc = [
                '_id' => MongoConnection::generateId(),
                'name' => 'User ' . substr($phone, -4),
                'email' => null,
                'phone' => $phone,
                'passwordHash' => null,
                'role' => 'CUSTOMER',
                'adminRole' => null,
                'permissions' => '[]',
                'avatar' => null,
                'city' => 'Delhi NCR',
                'isPhoneVerified' => true,
                'isBlocked' => false,
                'lastLoginAt' => $now,
                'failedLoginAttempts' => 0,
                'lockedUntil' => null,
                'createdAt' => $now,
                'updatedAt' => $now,
            ];
            $usersCol->insertOne($doc);
            $user = MongoConnection::normalizeDocument($doc);
        } elseif (!empty($user['isBlocked'])) {
            return Response::json(['detail' => 'Account suspended'], 403);
        } else {
            $usersCol->updateOne(
                ['_id' => $user['id']],
                ['$set' => ['isPhoneVerified' => true, 'lastLoginAt' => $now, 'updatedAt' => $now]]
            );
            $user = MongoHelpers::findOne('User', ['_id' => $user['id']]);
        }

        $signed = AuthMiddleware::signToken($user);
        unset($user['passwordHash']);

        return Response::json([
            'access_token' => $signed['token'],
            'token_type' => 'bearer',
            'user' => $user,
        ]);
    }

    public static function login(Request $req): Response
    {
        $identifier = trim((string) ($req->body('phone') ?? $req->body('email') ?? $req->body('identifier') ?? ''));
        $password = (string) ($req->body('password') ?? '');
        $filter = str_contains($identifier, '@') ? ['email' => strtolower($identifier)] : ['phone' => $identifier];

        $user = MongoHelpers::findOne('User', $filter);
        if ($user === null || empty($user['passwordHash']) || !password_verify($password, (string) $user['passwordHash'])) {
            return Response::json(['detail' => 'Invalid credentials'], 401);
        }

        $signed = AuthMiddleware::signToken($user);
        unset($user['passwordHash']);

        return Response::json([
            'access_token' => $signed['token'],
            'token_type' => 'bearer',
            'user' => $user,
        ]);
    }

    public static function addresses(Request $req): Response
    {
        $addresses = MongoHelpers::findAll(
            'Address',
            ['userId' => $req->user['id']],
            ['sort' => ['isDefault' => -1, 'createdAt' => -1]]
        );
        return Response::json($addresses);
    }

    public static function scrapRates(Request $req): Response
    {
        $materials = MongoHelpers::findAll(
            'ScrapMaterial',
            ['isActive' => true, 'isPublished' => true],
            ['sort' => ['name' => 1]]
        );
        $catMap = MongoHelpers::mapByIds('ScrapCategory', array_column($materials, 'categoryId'));
        foreach ($materials as &$m) {
            $m['category'] = $catMap[$m['categoryId'] ?? ''] ?? null;
        }
        unset($m);

        return Response::json(['materials' => $materials], 200, ['Cache-Control' => 'no-store, no-cache, must-revalidate']);
    }

    public static function availableDates(Request $req): Response
    {
        $dates = [];
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        for ($i = 0; $i < 14; $i++) {
            $dates[] = $today->modify("+{$i} days")->format('Y-m-d');
        }
        return Response::json(['available_dates' => $dates]);
    }

    public static function availableTimeslots(Request $req): Response
    {
        return Response::json([
            'available_timeslots' => [
                ['id' => 'slot-08-10', 'start_time' => '08:00 AM', 'end_time' => '10:00 AM', 'available' => true],
                ['id' => 'slot-10-12', 'start_time' => '10:00 AM', 'end_time' => '12:00 PM', 'available' => true],
                ['id' => 'slot-12-14', 'start_time' => '12:00 PM', 'end_time' => '02:00 PM', 'available' => true],
                ['id' => 'slot-14-16', 'start_time' => '02:00 PM', 'end_time' => '04:00 PM', 'available' => true],
                ['id' => 'slot-16-18', 'start_time' => '04:00 PM', 'end_time' => '06:00 PM', 'available' => true],
                ['id' => 'slot-18-20', 'start_time' => '06:00 PM', 'end_time' => '08:00 PM', 'available' => true],
            ],
        ]);
    }

    public static function createOrder(Request $req): Response
    {
        $bookingId = (string) ($req->body('booking_id') ?? $req->body('bookingId') ?? '');
        if ($bookingId === '') {
            return Response::json(['detail' => 'booking_id is required'], 400);
        }

        $booking = MongoHelpers::findOne('Booking', ['_id' => $bookingId, 'customerId' => $req->user['id']]);
        if ($booking === null) {
            return Response::json(['detail' => 'Booking not found'], 404);
        }
        $payment = MongoHelpers::findOne('Payment', ['bookingId' => $bookingId]);

        if (($booking['status'] ?? '') === 'CANCELLED' || ($booking['paymentStatus'] ?? '') === 'REFUNDED') {
            return Response::json(['detail' => 'Cannot create payment order for cancelled or refunded booking'], 409);
        }
        if (($booking['paymentStatus'] ?? '') === 'PAID' || ($payment['status'] ?? '') === 'PAID') {
            return Response::json(['detail' => 'Booking is already paid'], 409);
        }

        $liveMode = RazorpayService::isRazorpayLive();
        $expectedGateway = $liveMode ? 'RAZORPAY_LIVE' : 'RAZORPAY_SANDBOX';

        if ($payment !== null && !empty($payment['gatewayOrderId']) && ($payment['gateway'] ?? '') === $expectedGateway) {
            return Response::json([
                'order_id' => $payment['gatewayOrderId'],
                'amount' => $booking['totalAmount'],
                'amount_paise' => (int) round(((float) $booking['totalAmount']) * 100),
                'currency' => $payment['currency'] ?? 'INR',
                'key_id' => $liveMode ? (string) Env::get('RAZORPAY_KEY_ID', '') : 'rzp_test_metroease_sandbox',
                'mode' => $expectedGateway,
            ]);
        }

        $orderSession = RazorpayService::createRazorpayOrder(
            (float) $booking['totalAmount'],
            'INR',
            $booking['bookingNumber'],
            ['bookingId' => $booking['id'], 'bookingNumber' => $booking['bookingNumber'], 'userId' => $req->user['id']]
        );

        $now = MongoConnection::utcNow();
        if ($payment !== null) {
            MongoConnection::collection('Payment')->updateOne(
                ['_id' => $payment['id']],
                ['$set' => ['gateway' => $orderSession['mode'], 'gatewayOrderId' => $orderSession['orderId'], 'updatedAt' => $now]]
            );
        } else {
            MongoConnection::collection('Payment')->insertOne([
                '_id' => MongoConnection::generateId(),
                'bookingId' => $booking['id'],
                'userId' => $req->user['id'],
                'amount' => (float) $booking['totalAmount'],
                'currency' => $orderSession['currency'],
                'method' => 'ONLINE',
                'gateway' => $orderSession['mode'],
                'gatewayOrderId' => $orderSession['orderId'],
                'status' => 'PENDING',
                'refundAmount' => 0,
                'metadata' => '{}',
                'createdAt' => $now,
                'updatedAt' => $now,
            ]);
        }

        return Response::json([
            'order_id' => $orderSession['orderId'],
            'amount' => $booking['totalAmount'],
            'amount_paise' => $orderSession['amountPaise'],
            'currency' => $orderSession['currency'],
            'key_id' => $orderSession['keyId'],
            'mode' => $orderSession['mode'],
        ]);
    }

    public static function verifyPayment(Request $req): Response
    {
        $body = $req->body();
        $orderId = (string) ($body['razorpay_order_id'] ?? '');
        if ($orderId === '') {
            return Response::json(['detail' => 'razorpay_order_id is required'], 400);
        }

        $payment = MongoHelpers::findOne('Payment', ['gatewayOrderId' => $orderId, 'userId' => $req->user['id']]);
        if ($payment === null) {
            return Response::json(['detail' => 'Payment order not found'], 404);
        }

        $result = RazorpayService::verifyAndSettleBookingPayment([
            'bookingId' => $payment['bookingId'],
            'userId' => $req->user['id'],
            'gatewayOrderId' => $orderId,
            'gatewayPaymentId' => $body['razorpay_payment_id'] ?? null,
            'signature' => $body['razorpay_signature'] ?? null,
            'amount' => $body['amount'] ?? null,
            'currency' => $body['currency'] ?? null,
            'paymentChannel' => $body['payment_channel'] ?? 'Android Razorpay',
            'source' => 'ANDROID_V1',
        ]);

        $payload = ['status' => 'verified', 'booking_id' => $payment['bookingId']];
        if (!empty($result['idempotent'])) {
            $payload['idempotent'] = true;
        }
        return Response::json($payload);
    }

    public static function adminOrderStatistics(Request $req): Response
    {
        $bookingCol = MongoConnection::collection('Booking');
        $totalOrders = $bookingCol->countDocuments([]);
        $completedOrders = $bookingCol->countDocuments(['status' => 'COMPLETED']);
        $pendingOrders = $bookingCol->countDocuments(['status' => ['$in' => ['PENDING', 'CONFIRMED', 'ASSIGNED']]]);

        $paidPayments = MongoHelpers::findAll('Payment', ['status' => 'PAID'], ['projection' => ['amount' => 1]]);
        $totalRevenue = round(array_sum(array_column($paidPayments, 'amount')), 2);

        return Response::json([
            'total_orders' => $totalOrders,
            'completed_orders' => $completedOrders,
            'pending_orders' => $pendingOrders,
            'total_revenue' => $totalRevenue,
        ]);
    }

    public static function adminOrders(Request $req): Response
    {
        $page = max(1, (int) $req->query('page', 1));
        $pageSize = min(50, max(1, (int) $req->query('page_size', 20)));
        $status = trim((string) $req->query('status', ''));
        $search = trim((string) $req->query('search', ''));

        $filter = [];
        if ($status !== '') {
            $filter['status'] = $status;
        }
        if ($search !== '') {
            $regex = MongoHelpers::regexContains($search);
            $custIds = array_column(MongoHelpers::findAll('User', ['name' => $regex], ['projection' => ['_id' => 1]]), 'id');
            $or = [['bookingNumber' => $regex]];
            if ($custIds !== []) {
                $or[] = ['customerId' => ['$in' => $custIds]];
            }
            $filter['$or'] = $or;
        }

        $total = MongoConnection::collection('Booking')->countDocuments($filter);
        $orders = MongoHelpers::findAll('Booking', $filter, [
            'skip' => ($page - 1) * $pageSize,
            'limit' => $pageSize,
            'sort' => ['createdAt' => -1],
        ]);
        $enriched = BookingController::enrichBookings($orders);

        return Response::json([
            'orders' => $enriched,
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
        ]);
    }
}
