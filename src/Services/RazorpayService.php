<?php

declare(strict_types=1);

namespace UrbanPower\Services;

use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;

/**
 * Razorpay order creation, HMAC signature verification, payment fetch, and webhook settlement.
 * Mirrors backend/src/utils/razorpay.js.
 */
final class RazorpayService
{
    public static function isRazorpayLive(): bool
    {
        $keyId = (string) Env::get('RAZORPAY_KEY_ID', '');
        $keySecret = (string) Env::get('RAZORPAY_KEY_SECRET', '');
        $hasId = $keyId !== '';
        $hasSecret = $keySecret !== '';

        if ($hasId !== $hasSecret) {
            throw new HttpException('Razorpay gateway configuration is incomplete.', 503);
        }

        return $hasId && $hasSecret;
    }

    public static function toPaise(float|int|string $amountInRupees): int
    {
        $paise = (int) round(((float) $amountInRupees) * 100);
        if ($paise <= 0) {
            throw new HttpException('Invalid payment amount', 400);
        }
        return $paise;
    }

    public static function createRazorpayOrder(
        float $amountInRupees,
        string $currency = 'INR',
        ?string $receipt = null,
        array $notes = []
    ): array {
        $amountPaise = self::toPaise($amountInRupees);
        $normalizedCurrency = strtoupper($currency !== '' ? $currency : 'INR');

        if (!self::isRazorpayLive()) {
            return [
                'mode' => 'RAZORPAY_SANDBOX',
                'orderId' => 'order_' . bin2hex(random_bytes(8)),
                'amountPaise' => $amountPaise,
                'currency' => $normalizedCurrency,
                'keyId' => 'rzp_test_metroease_sandbox',
            ];
        }

        $keyId = (string) Env::get('RAZORPAY_KEY_ID', '');
        $keySecret = (string) Env::get('RAZORPAY_KEY_SECRET', '');
        $timeoutMs = max(2000, (int) Env::get('RAZORPAY_TIMEOUT_MS', '10000'));

        $payload = [
            'amount' => $amountPaise,
            'currency' => $normalizedCurrency,
            'receipt' => substr($receipt ?: ('rcpt_' . time()), 0, 40),
            'payment_capture' => 1,
            'notes' => $notes,
        ];

        $res = self::razorpayHttp(
            'POST',
            'https://api.razorpay.com/v1/orders',
            $keyId,
            $keySecret,
            $payload,
            $timeoutMs
        );

        $data = $res['data'];
        if ($res['status'] >= 400 || empty($data['id'])) {
            throw new HttpException('Failed to create payment order with gateway.', 502);
        }
        if ((int) ($data['amount'] ?? 0) !== $amountPaise || strtoupper((string) ($data['currency'] ?? '')) !== $normalizedCurrency) {
            throw new HttpException('Gateway order amount or currency mismatch.', 502);
        }

        return [
            'mode' => 'RAZORPAY_LIVE',
            'orderId' => (string) $data['id'],
            'amountPaise' => (int) $data['amount'],
            'currency' => (string) $data['currency'],
            'keyId' => $keyId,
        ];
    }

    public static function verifyPaymentSignature(
        string $orderId,
        string $paymentId,
        string $signature,
        ?string $secret = null
    ): bool {
        $sec = $secret ?? (string) Env::get('RAZORPAY_KEY_SECRET', '');
        if ($orderId === '' || $paymentId === '' || $signature === '' || $sec === '') {
            return false;
        }
        $expected = hash_hmac('sha256', "{$orderId}|{$paymentId}", $sec);
        return hash_equals($expected, trim($signature));
    }

    public static function verifyWebhookSignature(
        string $rawBody,
        string $signature,
        ?string $secret = null
    ): bool {
        $sec = $secret ?? (string) Env::get('RAZORPAY_WEBHOOK_SECRET', '');
        if ($rawBody === '' || $signature === '' || $sec === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $sec);
        return hash_equals($expected, trim($signature));
    }

    public static function fetchRazorpayPaymentDetails(string $paymentId): array
    {
        $keyId = (string) Env::get('RAZORPAY_KEY_ID', '');
        $keySecret = (string) Env::get('RAZORPAY_KEY_SECRET', '');
        $timeoutMs = max(2000, (int) Env::get('RAZORPAY_TIMEOUT_MS', '10000'));

        $res = self::razorpayHttp(
            'GET',
            'https://api.razorpay.com/v1/payments/' . rawurlencode($paymentId),
            $keyId,
            $keySecret,
            null,
            $timeoutMs
        );

        if ($res['status'] >= 400 || empty($res['data']['id'])) {
            throw new HttpException('Unable to verify payment status with gateway.', 502);
        }

        return $res['data'];
    }

    public static function verifyAndSettleBookingPayment(array $params): array
    {
        $bookingId = (string) $params['bookingId'];
        $userId = (string) $params['userId'];
        $gatewayOrderId = isset($params['gatewayOrderId']) ? trim((string) $params['gatewayOrderId']) : '';
        $gatewayPaymentId = isset($params['gatewayPaymentId']) ? trim((string) $params['gatewayPaymentId']) : '';
        $signature = isset($params['signature']) ? trim((string) $params['signature']) : '';
        $amount = $params['amount'] ?? null;
        $currency = isset($params['currency']) ? strtoupper(trim((string) $params['currency'])) : null;
        $paymentChannel = (string) ($params['paymentChannel'] ?? 'UPI / Card');
        $source = (string) ($params['source'] ?? 'CLIENT');

        $booking = MongoHelpers::findOne('Booking', ['_id' => $bookingId, 'customerId' => $userId]);
        if ($booking === null) {
            throw new HttpException('Booking not found', 404);
        }

        $payment = MongoHelpers::findOne('Payment', ['bookingId' => $bookingId]);
        if ($payment === null) {
            throw new HttpException('Payment record not found for booking', 400);
        }

        if (
            ($booking['status'] ?? '') === 'CANCELLED'
            || ($payment['status'] ?? '') === 'REFUNDED'
            || ($booking['paymentStatus'] ?? '') === 'REFUNDED'
        ) {
            throw new HttpException('Cannot verify payment for a cancelled or refunded booking', 409);
        }

        $items = MongoHelpers::findAll('BookingItem', ['bookingId' => $bookingId]);

        if (($payment['status'] ?? '') === 'PAID') {
            if (
                $gatewayPaymentId !== ''
                && !empty($payment['gatewayPaymentId'])
                && $gatewayPaymentId !== $payment['gatewayPaymentId']
            ) {
                throw new HttpException('Booking is already paid with a different payment transaction', 409);
            }
            $booking['items'] = $items;
            $booking['payment'] = $payment;
            return ['booking' => $booking, 'idempotent' => true];
        }

        $expectedOrderId = (string) ($payment['gatewayOrderId'] ?? '');
        $expectedPaise = self::toPaise($payment['amount']);
        $expectedCurrency = strtoupper((string) ($payment['currency'] ?? 'INR'));

        if ($gatewayOrderId !== '' && $gatewayOrderId !== $expectedOrderId) {
            throw new HttpException('Payment order ID mismatch', 400);
        }
        if ($amount !== null && $amount !== '' && self::toPaise($amount) !== $expectedPaise) {
            throw new HttpException('Payment amount mismatch', 400);
        }
        if ($currency !== null && $currency !== '' && $currency !== $expectedCurrency) {
            throw new HttpException('Payment currency mismatch', 400);
        }

        $requiresLive = ($payment['gateway'] ?? '') === 'RAZORPAY_LIVE' || self::isRazorpayLive();
        $resolvedChannel = $paymentChannel;
        $finalPaymentId = $gatewayPaymentId;

        if ($requiresLive) {
            if ($expectedOrderId === '' || $finalPaymentId === '' || $signature === '') {
                throw new HttpException('Missing required payment ID or Razorpay signature', 400);
            }
            if (!self::verifyPaymentSignature($expectedOrderId, $finalPaymentId, $signature)) {
                throw new HttpException('Payment signature verification failed', 400);
            }

            $rp = self::fetchRazorpayPaymentDetails($finalPaymentId);
            $rpStatus = strtolower((string) ($rp['status'] ?? ''));
            if (
                ($rp['id'] ?? '') !== $finalPaymentId
                || ($rp['order_id'] ?? '') !== $expectedOrderId
                || (int) ($rp['amount'] ?? 0) !== $expectedPaise
                || strtoupper((string) ($rp['currency'] ?? '')) !== $expectedCurrency
                || !in_array($rpStatus, ['captured', 'authorized'], true)
            ) {
                throw new HttpException('Gateway payment details did not match booking order', 400);
            }
            if (!empty($rp['notes']['bookingId']) && $rp['notes']['bookingId'] !== $booking['id']) {
                throw new HttpException('Gateway payment booking ID mismatch', 400);
            }
            if (!empty($rp['method'])) {
                $resolvedChannel = strtoupper((string) $rp['method']) . " ({$paymentChannel})";
            }
        } else {
            if (($payment['gateway'] ?? '') !== 'RAZORPAY_SANDBOX') {
                throw new HttpException('Sandbox verification is only allowed for sandbox orders', 400);
            }
            if ($finalPaymentId === '') {
                $finalPaymentId = 'pay_' . bin2hex(random_bytes(6));
            }
        }

        $now = MongoConnection::utcNow();
        $claimResult = MongoConnection::collection('Payment')->updateOne(
            ['_id' => $payment['id'], 'status' => ['$in' => ['PENDING', 'FAILED']]],
            [
                '$set' => [
                    'status' => 'PAID',
                    'gatewayPaymentId' => $finalPaymentId,
                    'metadata' => json_encode([
                        'paymentChannel' => $resolvedChannel,
                        'source' => $source,
                        'verifiedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                    ], JSON_UNESCAPED_SLASHES),
                    'updatedAt' => $now,
                ],
            ]
        );

        if ($claimResult->getModifiedCount() === 0) {
            $existingBooking = MongoHelpers::findOne('Booking', ['_id' => $bookingId]);
            $existingPayment = MongoHelpers::findOne('Payment', ['bookingId' => $bookingId]);
            $existingBooking['items'] = $items;
            $existingBooking['payment'] = $existingPayment;
            return ['booking' => $existingBooking, 'idempotent' => true];
        }

        $nextStatus = ($booking['status'] ?? '') === 'PENDING' ? 'CONFIRMED' : $booking['status'];
        MongoConnection::collection('Booking')->updateOne(
            ['_id' => $bookingId],
            ['$set' => ['paymentStatus' => 'PAID', 'status' => $nextStatus, 'updatedAt' => $now]]
        );

        $updatedBooking = MongoHelpers::findOne('Booking', ['_id' => $bookingId]);
        $updatedPayment = MongoHelpers::findOne('Payment', ['bookingId' => $bookingId]);
        $updatedBooking['items'] = $items;
        $updatedBooking['payment'] = $updatedPayment;

        MongoConnection::collection('Notification')->insertOne([
            '_id' => MongoConnection::generateId(),
            'userId' => $booking['customerId'],
            'audience' => 'USER',
            'title' => 'Payment Received & Confirmed #' . $updatedBooking['bookingNumber'],
            'message' => "₹{$updatedBooking['totalAmount']} paid via {$resolvedChannel}. Share OTP {$updatedBooking['completionOtp']} only upon job completion.",
            'type' => 'BOOKING',
            'isRead' => false,
            'createdAt' => $now,
        ]);

        return ['booking' => $updatedBooking, 'idempotent' => false];
    }

    public static function handleRazorpayWebhook(string $rawBody, string $signature): array
    {
        $webhookSecret = (string) Env::get('RAZORPAY_WEBHOOK_SECRET', '');
        if ($webhookSecret === '') {
            throw new HttpException('Razorpay webhook secret is not configured', 503);
        }
        if (!self::verifyWebhookSignature($rawBody, $signature, $webhookSecret)) {
            throw new HttpException('Invalid Razorpay webhook signature', 400);
        }

        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new HttpException('Invalid webhook JSON payload', 400);
        }

        $eventType = (string) ($event['event'] ?? '');
        $paymentEntity = $event['payload']['payment']['entity'] ?? [];
        $orderEntity = $event['payload']['order']['entity'] ?? [];

        $gatewayOrderId = $paymentEntity['order_id'] ?? $orderEntity['id'] ?? null;
        $gatewayPaymentId = $paymentEntity['id'] ?? null;
        $amountPaise = $paymentEntity['amount'] ?? $orderEntity['amount'] ?? null;
        $currency = strtoupper((string) ($paymentEntity['currency'] ?? $orderEntity['currency'] ?? 'INR'));
        $noteBookingId = $paymentEntity['notes']['bookingId'] ?? $orderEntity['notes']['bookingId'] ?? null;

        if (!$gatewayOrderId) {
            return ['received' => true, 'ignored' => true, 'reason' => 'No order_id in event'];
        }

        $payment = MongoHelpers::findOne('Payment', ['gatewayOrderId' => (string) $gatewayOrderId]);
        if ($payment === null) {
            return ['received' => true, 'ignored' => true, 'reason' => 'Order not found'];
        }

        $booking = MongoHelpers::findOne('Booking', ['_id' => $payment['bookingId']]);
        if ($booking === null) {
            return ['received' => true, 'ignored' => true, 'reason' => 'Order not found'];
        }

        if ($noteBookingId && $noteBookingId !== $payment['bookingId']) {
            throw new HttpException('Webhook booking ID mismatch', 400);
        }
        if ($amountPaise !== null && (int) $amountPaise !== self::toPaise($payment['amount'])) {
            throw new HttpException('Webhook amount mismatch', 400);
        }
        if ($currency !== strtoupper((string) ($payment['currency'] ?? 'INR'))) {
            throw new HttpException('Webhook currency mismatch', 400);
        }

        if ($eventType === 'payment.captured' || $eventType === 'order.paid') {
            if (($payment['status'] ?? '') === 'PAID') {
                return ['received' => true, 'idempotent' => true, 'bookingId' => $payment['bookingId']];
            }
            if (($booking['status'] ?? '') === 'CANCELLED' || ($payment['status'] ?? '') === 'REFUNDED') {
                return ['received' => true, 'ignored' => true, 'reason' => 'Booking cancelled or refunded'];
            }

            $now = MongoConnection::utcNow();
            $claimed = MongoConnection::collection('Payment')->updateOne(
                ['_id' => $payment['id'], 'status' => ['$in' => ['PENDING', 'FAILED']]],
                [
                    '$set' => [
                        'status' => 'PAID',
                        'gatewayPaymentId' => $gatewayPaymentId ?: ($payment['gatewayPaymentId'] ?? null),
                        'metadata' => json_encode([
                            'paymentChannel' => !empty($paymentEntity['method'])
                                ? strtoupper((string) $paymentEntity['method'])
                                : 'Razorpay Webhook',
                            'source' => 'WEBHOOK',
                            'eventType' => $eventType,
                            'verifiedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                        ], JSON_UNESCAPED_SLASHES),
                        'updatedAt' => $now,
                    ],
                ]
            );

            if ($claimed->getModifiedCount() > 0) {
                $nextStatus = ($booking['status'] ?? '') === 'PENDING' ? 'CONFIRMED' : $booking['status'];
                MongoConnection::collection('Booking')->updateOne(
                    ['_id' => $payment['bookingId']],
                    ['$set' => ['paymentStatus' => 'PAID', 'status' => $nextStatus, 'updatedAt' => $now]]
                );

                MongoConnection::collection('Notification')->insertOne([
                    '_id' => MongoConnection::generateId(),
                    'userId' => $payment['userId'],
                    'audience' => 'USER',
                    'title' => 'Payment Received & Confirmed #' . $booking['bookingNumber'],
                    'message' => "₹{$booking['totalAmount']} confirmed via Razorpay. Share OTP {$booking['completionOtp']} only upon job completion.",
                    'type' => 'BOOKING',
                    'isRead' => false,
                    'createdAt' => $now,
                ]);
            }

            return ['received' => true, 'settled' => true, 'bookingId' => $payment['bookingId']];
        }

        if ($eventType === 'payment.failed' && ($payment['status'] ?? '') === 'PENDING') {
            MongoConnection::collection('Payment')->updateOne(
                ['_id' => $payment['id'], 'status' => 'PENDING'],
                [
                    '$set' => [
                        'status' => 'FAILED',
                        'gatewayPaymentId' => $gatewayPaymentId ?: ($payment['gatewayPaymentId'] ?? null),
                        'metadata' => json_encode([
                            'source' => 'WEBHOOK',
                            'eventType' => $eventType,
                            'errorCode' => $paymentEntity['error_code'] ?? 'PAYMENT_FAILED',
                            'failedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                        ], JSON_UNESCAPED_SLASHES),
                        'updatedAt' => MongoConnection::utcNow(),
                    ],
                ]
            );
            return ['received' => true, 'failedRecorded' => true, 'bookingId' => $payment['bookingId']];
        }

        return ['received' => true, 'ignored' => true, 'eventType' => $eventType];
    }

    private static function razorpayHttp(
        string $method,
        string $url,
        string $keyId,
        string $keySecret,
        ?array $payload,
        int $timeoutMs
    ): array {
        $auth = base64_encode("{$keyId}:{$keySecret}");
        $headers = [
            "Authorization: Basic {$auth}",
            'Content-Type: application/json',
        ];
        $timeoutSec = max(2, (int) ceil($timeoutMs / 1000));

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $payload !== null ? (json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}') : '',
                'timeout' => $timeoutSec,
                'ignore_errors' => true,
            ],
        ]);

        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            throw new HttpException('Unable to reach payment gateway. Please try again.', 502);
        }

        $status = 200;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $status = (int) $m[1];
        }

        return ['status' => $status, 'data' => json_decode($raw, true) ?: []];
    }
}
