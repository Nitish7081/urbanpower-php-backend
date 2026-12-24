<?php

declare(strict_types=1);

namespace UrbanPower\Controllers;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Services\MongoHelpers;
use UrbanPower\Services\PricingService;
use UrbanPower\Services\RazorpayService;

/**
 * Customer Bookings, Payment Verification, Reviews, and Razorpay Webhook controller.
 * Mirrors backend/src/routes/bookings.js + /api/payments/webhook/razorpay.
 */
final class BookingController
{
    public static function preview(Request $req): Response
    {
        $body = $req->body();
        $items = $body['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw new HttpException('Cart cannot be empty', 400);
        }
        $couponCode = isset($body['couponCode']) ? (string) $body['couponCode'] : null;

        $pricing = PricingService::calculateBookingPricing($items, $couponCode);

        return Response::json([
            'subtotal' => $pricing['subtotal'],
            'discountAmount' => $pricing['discountAmount'],
            'taxAmount' => $pricing['taxAmount'],
            'convenienceFee' => $pricing['convenienceFee'],
            'totalAmount' => $pricing['totalAmount'],
            'taxRate' => $pricing['taxRate'],
            'appliedCoupon' => $pricing['appliedCoupon'] ? [
                'code' => $pricing['appliedCoupon']['code'],
                'title' => $pricing['appliedCoupon']['title'],
            ] : null,
        ]);
    }

    public static function create(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'items' => 'required|array',
            'addressId' => 'optional|string',
            'address' => 'optional|array',
            'scheduledDate' => 'required|string|min:8',
            'scheduledSlot' => 'required|string|min:3',
            'paymentMethod' => 'required|in:ONLINE,COD',
            'couponCode' => 'optional|nullable|string',
            'notes' => 'optional|string|max:500',
        ]);

        if ($v['items'] === []) {
            throw new HttpException('Select at least one service', 400);
        }

        if ($v['paymentMethod'] === 'COD') {
            $settings = PricingService::getSettingsMap();
            if (($settings['codEnabled'] ?? 'true') === 'false') {
                throw new HttpException('Cash on Delivery is currently disabled by admin', 400);
            }
        }

        $addressObj = $v['address'] ?? null;
        if (!empty($v['addressId'])) {
            $saved = MongoHelpers::findOne('Address', [
                '_id' => (string) $v['addressId'],
                'userId' => $req->user['id'],
            ]);
            if ($saved === null) {
                throw new HttpException('Selected address not found', 404);
            }
            $addressObj = [
                'label' => $saved['label'],
                'fullAddress' => $saved['fullAddress'],
                'landmark' => $saved['landmark'] ?? null,
                'city' => $saved['city'],
                'state' => $saved['state'],
                'pincode' => $saved['pincode'],
            ];
        }

        if (!is_array($addressObj) || empty($addressObj['fullAddress']) || empty($addressObj['city']) || !preg_match('/^\d{6}$/', (string) ($addressObj['pincode'] ?? ''))) {
            throw new HttpException('Service address is required', 400);
        }

        $pricing = PricingService::calculateBookingPricing(
            $v['items'],
            isset($v['couponCode']) ? (string) $v['couponCode'] : null
        );

        $bookingId = 'bk_' . bin2hex(random_bytes(10));
        $bookingNumber = 'ME-' . gmdate('Y') . '-' . random_int(1000, 9999);
        $completionOtp = (string) random_int(1000, 9999);
        $isCod = $v['paymentMethod'] === 'COD';

        $orderSession = $isCod ? null : RazorpayService::createRazorpayOrder(
            $pricing['totalAmount'],
            'INR',
            $bookingNumber,
            ['bookingId' => $bookingId, 'bookingNumber' => $bookingNumber, 'userId' => $req->user['id']]
        );
        $gatewayOrderId = $orderSession['orderId'] ?? null;
        $now = MongoConnection::utcNow();

        if ($pricing['appliedCoupon'] !== null) {
            MongoConnection::collection('Coupon')->updateOne(
                ['_id' => $pricing['appliedCoupon']['id']],
                ['$inc' => ['usedCount' => 1]]
            );
        }

        $bookingDoc = [
            '_id' => $bookingId,
            'bookingNumber' => $bookingNumber,
            'customerId' => $req->user['id'],
            'providerId' => null,
            'addressSnapshot' => json_encode($addressObj, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'scheduledDate' => trim((string) $v['scheduledDate']),
            'scheduledSlot' => trim((string) $v['scheduledSlot']),
            'status' => $isCod ? 'CONFIRMED' : 'PENDING',
            'paymentMethod' => $v['paymentMethod'],
            'paymentStatus' => 'PENDING',
            'subtotal' => $pricing['subtotal'],
            'discountAmount' => $pricing['discountAmount'],
            'taxAmount' => $pricing['taxAmount'],
            'convenienceFee' => $pricing['convenienceFee'],
            'totalAmount' => $pricing['totalAmount'],
            'couponCode' => $pricing['appliedCoupon']['code'] ?? null,
            'completionOtp' => $completionOtp,
            'notes' => !empty($v['notes']) ? trim((string) $v['notes']) : null,
            'cancellationReason' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('Booking')->insertOne($bookingDoc);

        $createdItems = [];
        foreach ($pricing['resolvedItems'] as $item) {
            $itemDoc = [
                '_id' => MongoConnection::generateId(),
                'bookingId' => $bookingId,
                'serviceId' => $item['serviceId'],
                'title' => $item['title'],
                'unitPrice' => $item['unitPrice'],
                'quantity' => $item['quantity'],
                'totalPrice' => $item['totalPrice'],
                'unitLabel' => $item['unitLabel'],
            ];
            MongoConnection::collection('BookingItem')->insertOne($itemDoc);
            $createdItems[] = MongoConnection::normalizeDocument($itemDoc);
        }

        $paymentDoc = [
            '_id' => MongoConnection::generateId(),
            'bookingId' => $bookingId,
            'userId' => $req->user['id'],
            'amount' => $pricing['totalAmount'],
            'currency' => 'INR',
            'method' => $v['paymentMethod'],
            'gateway' => $isCod ? 'COD' : $orderSession['mode'],
            'gatewayOrderId' => $gatewayOrderId,
            'gatewayPaymentId' => null,
            'status' => 'PENDING',
            'refundAmount' => 0,
            'refundReason' => null,
            'refundedAt' => null,
            'metadata' => '{}',
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('Payment')->insertOne($paymentDoc);

        if ($isCod) {
            MongoConnection::collection('Notification')->insertOne([
                '_id' => MongoConnection::generateId(),
                'userId' => $req->user['id'],
                'audience' => 'USER',
                'title' => "Booking Confirmed #{$bookingNumber}",
                'message' => "Scheduled for {$bookingDoc['scheduledDate']} ({$bookingDoc['scheduledSlot']}). Completion OTP: {$completionOtp}.",
                'type' => 'BOOKING',
                'isRead' => false,
                'createdAt' => $now,
            ]);
        }

        $booking = MongoConnection::normalizeDocument($bookingDoc);
        $booking['items'] = $createdItems;
        $booking['payment'] = MongoConnection::normalizeDocument($paymentDoc);

        return Response::json([
            'booking' => $booking,
            'paymentSession' => $isCod ? null : [
                'mode' => $orderSession['mode'],
                'orderId' => $orderSession['orderId'],
                'amount' => $pricing['totalAmount'],
                'amountPaise' => $orderSession['amountPaise'],
                'currency' => $orderSession['currency'],
                'keyId' => $orderSession['keyId'],
            ],
        ], 201);
    }

    public static function verifyPayment(Request $req): Response
    {
        $body = $req->body();
        $result = RazorpayService::verifyAndSettleBookingPayment([
            'bookingId' => (string) $req->param('id', ''),
            'userId' => $req->user['id'],
            'gatewayOrderId' => $body['gatewayOrderId'] ?? $body['razorpay_order_id'] ?? null,
            'gatewayPaymentId' => $body['gatewayPaymentId'] ?? $body['razorpay_payment_id'] ?? null,
            'signature' => $body['signature'] ?? $body['razorpay_signature'] ?? null,
            'amount' => $body['amount'] ?? null,
            'currency' => $body['currency'] ?? null,
            'paymentChannel' => $body['paymentChannel'] ?? 'UPI / Card',
            'source' => 'WEB_CLIENT',
        ]);

        $payload = ['booking' => $result['booking']];
        if (!empty($result['idempotent'])) {
            $payload['idempotent'] = true;
        }
        return Response::json($payload);
    }

    public static function myBookings(Request $req): Response
    {
        $status = trim((string) $req->query('status', ''));
        $filter = ['customerId' => $req->user['id']];
        if ($status !== '' && $status !== 'ALL') {
            $filter['status'] = $status;
        }

        $bookings = MongoHelpers::findAll('Booking', $filter, ['sort' => ['createdAt' => -1]]);
        $enriched = self::enrichBookings($bookings);

        foreach ($enriched as &$b) {
            $b['address'] = MongoHelpers::safeJsonParse($b['addressSnapshot'] ?? '{}', []);
        }
        unset($b);

        return Response::json(['bookings' => $enriched]);
    }

    public static function getById(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $booking = MongoHelpers::findOne('Booking', ['_id' => $id]);
        if ($booking === null) {
            throw new HttpException('Booking not found', 404);
        }

        $isOwner = ($booking['customerId'] ?? '') === $req->user['id'];
        $isAssignedProvider = ($booking['providerId'] ?? '') === $req->user['id'];
        $isAdmin = ($req->user['role'] ?? '') === 'ADMIN';

        if (!$isOwner && !$isAssignedProvider && !$isAdmin) {
            throw new HttpException('Access denied to this booking', 403);
        }

        $enriched = self::enrichBookings([$booking])[0];
        $enriched['address'] = MongoHelpers::safeJsonParse($enriched['addressSnapshot'] ?? '{}', []);

        if ($isAssignedProvider && !$isOwner && !$isAdmin && ($enriched['status'] ?? '') !== 'COMPLETED') {
            unset($enriched['completionOtp']);
        }

        return Response::json(['booking' => $enriched]);
    }

    public static function cancel(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $booking = MongoHelpers::findOne('Booking', ['_id' => $id, 'customerId' => $req->user['id']]);
        if ($booking === null) {
            throw new HttpException('Booking not found', 404);
        }
        if (in_array($booking['status'] ?? '', ['IN_PROGRESS', 'COMPLETED', 'CANCELLED'], true)) {
            throw new HttpException("Cannot cancel booking in {$booking['status']} state", 400);
        }

        $body = $req->body();
        $reason = !empty($body['reason']) ? trim((string) $body['reason']) : 'Cancelled by customer';
        $shouldRefund = ($booking['paymentStatus'] ?? '') === 'PAID';
        $now = MongoConnection::utcNow();

        if ($shouldRefund) {
            MongoConnection::collection('Payment')->updateOne(
                ['bookingId' => $booking['id']],
                ['$set' => ['status' => 'REFUNDED', 'updatedAt' => $now]]
            );
        }

        MongoConnection::collection('Booking')->updateOne(
            ['_id' => $booking['id']],
            [
                '$set' => [
                    'status' => 'CANCELLED',
                    'cancellationReason' => $reason,
                    'paymentStatus' => $shouldRefund ? 'REFUNDED' : $booking['paymentStatus'],
                    'updatedAt' => $now,
                ],
            ]
        );

        return Response::json(['booking' => MongoHelpers::findOne('Booking', ['_id' => $booking['id']])]);
    }

    public static function review(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $booking = MongoHelpers::findOne('Booking', ['_id' => $id, 'customerId' => $req->user['id']]);
        if ($booking === null) {
            throw new HttpException('Booking not found', 404);
        }
        if (($booking['status'] ?? '') !== 'COMPLETED') {
            throw new HttpException('Reviews can only be submitted after job completion', 400);
        }

        $v = Validator::validate($req->body(), [
            'serviceId' => 'required|string|min:1',
            'rating' => 'required|int|min:1|max:5',
            'comment' => 'required|string|min:5',
        ]);

        $serviceId = (string) $v['serviceId'];
        $existing = MongoHelpers::findOne('Review', [
            'bookingId' => $booking['id'],
            'serviceId' => $serviceId,
            'customerId' => $req->user['id'],
        ]);
        if ($existing !== null) {
            throw new HttpException('You already reviewed this service for this booking', 409);
        }

        $now = MongoConnection::utcNow();
        $reviewDoc = [
            '_id' => MongoConnection::generateId(),
            'bookingId' => $booking['id'],
            'serviceId' => $serviceId,
            'customerId' => $req->user['id'],
            'providerId' => $booking['providerId'] ?? null,
            'rating' => (int) $v['rating'],
            'comment' => trim((string) $v['comment']),
            'isApproved' => true,
            'createdAt' => $now,
        ];
        MongoConnection::collection('Review')->insertOne($reviewDoc);

        $svcReviews = MongoHelpers::findAll('Review', ['serviceId' => $serviceId, 'isApproved' => true]);
        $svcAvg = count($svcReviews) > 0
            ? round(array_sum(array_column($svcReviews, 'rating')) / count($svcReviews), 2)
            : (float) $v['rating'];

        MongoConnection::collection('Service')->updateOne(
            ['_id' => $serviceId],
            ['$set' => ['rating' => $svcAvg, 'reviewCount' => count($svcReviews), 'updatedAt' => $now]]
        );

        if (!empty($booking['providerId'])) {
            $provReviews = MongoHelpers::findAll('Review', ['providerId' => $booking['providerId'], 'isApproved' => true]);
            $provAvg = count($provReviews) > 0
                ? round(array_sum(array_column($provReviews, 'rating')) / count($provReviews), 2)
                : (float) $v['rating'];

            MongoConnection::collection('ServiceProviderProfile')->updateMany(
                ['userId' => $booking['providerId']],
                ['$set' => ['rating' => $provAvg, 'updatedAt' => $now]]
            );
        }

        return Response::json(['review' => MongoConnection::normalizeDocument($reviewDoc)], 201);
    }

    public static function webhookRazorpay(Request $req): Response
    {
        $signature = (string) ($req->header('x-razorpay-signature', '') ?? '');
        $rawBody = $req->rawBody() !== ''
            ? $req->rawBody()
            : (json_encode($req->body(), JSON_UNESCAPED_SLASHES) ?: '{}');

        return Response::json(RazorpayService::handleRazorpayWebhook($rawBody, $signature));
    }

    public static function enrichBookings(array $bookings): array
    {
        if ($bookings === []) {
            return [];
        }
        $bookingIds = array_column($bookings, 'id');
        $itemsAll = MongoHelpers::findAll('BookingItem', ['bookingId' => ['$in' => $bookingIds]]);
        $paymentsAll = MongoHelpers::findAll('Payment', ['bookingId' => ['$in' => $bookingIds]]);
        $reviewsAll = MongoHelpers::findAll('Review', ['bookingId' => ['$in' => $bookingIds]]);

        $svcMap = MongoHelpers::mapByIds('Service', array_column($itemsAll, 'serviceId'));
        $catMap = MongoHelpers::mapByIds('Category', array_column($svcMap, 'categoryId'));
        $custMap = MongoHelpers::mapByIds('User', array_column($bookings, 'customerId'), ['name' => 1, 'phone' => 1, 'email' => 1]);
        $provIds = array_values(array_filter(array_column($bookings, 'providerId')));
        $provMap = MongoHelpers::mapByIds('User', $provIds, ['name' => 1, 'phone' => 1]);
        $profAll = $provIds !== [] ? MongoHelpers::findAll('ServiceProviderProfile', ['userId' => ['$in' => $provIds]]) : [];
        $profByUser = [];
        foreach ($profAll as $p) {
            $profByUser[$p['userId']] = [
                'businessName' => $p['businessName'],
                'rating' => $p['rating'],
                'experienceYears' => $p['experienceYears'],
            ];
        }

        $itemsByBooking = [];
        foreach ($itemsAll as $it) {
            $svc = $svcMap[$it['serviceId'] ?? ''] ?? null;
            if ($svc !== null) {
                $svc['category'] = $catMap[$svc['categoryId'] ?? ''] ?? null;
            }
            $it['service'] = $svc;
            $itemsByBooking[$it['bookingId']][] = $it;
        }
        $paymentByBooking = [];
        foreach ($paymentsAll as $p) {
            $paymentByBooking[$p['bookingId']] = $p;
        }
        $reviewsByBooking = [];
        foreach ($reviewsAll as $r) {
            $reviewsByBooking[$r['bookingId']][] = $r;
        }

        foreach ($bookings as &$b) {
            $bid = $b['id'];
            $joinedItems = $itemsByBooking[$bid] ?? [];
            $b['items'] = $joinedItems !== [] ? $joinedItems : (is_array($b['items'] ?? null) ? $b['items'] : []);
            $b['payment'] = $paymentByBooking[$bid] ?? ($b['payment'] ?? null);
            $b['reviews'] = $reviewsByBooking[$bid] ?? [];
            $b['customer'] = $custMap[$b['customerId'] ?? ''] ?? (
                !empty($b['customerName']) || !empty($b['customerPhone'])
                    ? ['name' => $b['customerName'] ?? 'Customer', 'phone' => $b['customerPhone'] ?? '', 'email' => $b['customerEmail'] ?? null]
                    : null
            );
            if (!empty($b['providerId']) && isset($provMap[$b['providerId']])) {
                $prov = $provMap[$b['providerId']];
                $prov['providerProfile'] = $profByUser[$b['providerId']] ?? null;
                $b['provider'] = $prov;
            } else {
                $b['provider'] = null;
            }
        }
        unset($b);

        return $bookings;
    }
}
