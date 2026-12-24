<?php

declare(strict_types=1);

namespace UrbanPower\Controllers\Admin;

use MongoDB\BSON\UTCDateTime;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Controllers\BookingController;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Services\AuditService;
use UrbanPower\Services\MongoHelpers;

/**
 * Admin Finance: Payments, Refunds, Partner Payouts, Coupons, and Revenue Reports.
 * Mirrors backend/src/routes/admin/finance.js.
 */
final class FinanceController
{
    public static function payments(Request $req): Response
    {
        $status = trim((string) $req->query('status', ''));
        $method = trim((string) $req->query('method', ''));
        $q = trim((string) $req->query('q', ''));

        $filter = [];
        if ($status !== '' && $status !== 'ALL') {
            $filter['status'] = $status;
        }
        if ($method !== '' && $method !== 'ALL') {
            $filter['method'] = $method;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $bookingIds = array_column(MongoHelpers::findAll('Booking', ['bookingNumber' => $regex], ['projection' => ['_id' => 1]]), 'id');
            $userIds = array_column(MongoHelpers::findAll('User', ['name' => $regex], ['projection' => ['_id' => 1]]), 'id');
            $or = [['gatewayPaymentId' => $regex], ['gatewayOrderId' => $regex]];
            if ($bookingIds !== []) {
                $or[] = ['bookingId' => ['$in' => $bookingIds]];
            }
            if ($userIds !== []) {
                $or[] = ['userId' => ['$in' => $userIds]];
            }
            $filter['$or'] = $or;
        }

        $payments = MongoHelpers::findAll('Payment', $filter, ['sort' => ['createdAt' => -1]]);
        $bookingMap = MongoHelpers::mapByIds('Booking', array_column($payments, 'bookingId'), ['bookingNumber' => 1, 'status' => 1, 'scheduledDate' => 1]);
        $userMap = MongoHelpers::mapByIds('User', array_column($payments, 'userId'), ['name' => 1, 'email' => 1, 'phone' => 1]);

        foreach ($payments as &$p) {
            $p['booking'] = $bookingMap[$p['bookingId'] ?? ''] ?? null;
            $p['user'] = $userMap[$p['userId'] ?? ''] ?? null;
        }
        unset($p);

        return Response::json(['payments' => $payments]);
    }

    public static function updatePayment(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $status = (string) ($req->body('status') ?? '');
        $existing = MongoHelpers::findOne('Payment', ['_id' => $id]);
        if ($existing === null) {
            throw new HttpException('Payment not found', 404);
        }

        $now = MongoConnection::utcNow();
        MongoConnection::collection('Payment')->updateOne(['_id' => $id], ['$set' => ['status' => $status, 'updatedAt' => $now]]);
        MongoConnection::collection('Booking')->updateOne(['_id' => $existing['bookingId']], ['$set' => ['paymentStatus' => $status, 'updatedAt' => $now]]);

        AuditService::record('PAYMENT_STATUS_UPDATED', 'Payment', $id, ['status' => $status], $req);

        return Response::json(['payment' => MongoHelpers::findOne('Payment', ['_id' => $id])]);
    }

    public static function refundPayment(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $v = Validator::validate($req->body(), [
            'refundAmount' => 'required|numeric|min:0.01',
            'refundReason' => 'required|string|min:3',
        ]);

        $existing = MongoHelpers::findOne('Payment', ['_id' => $id]);
        if ($existing === null) {
            throw new HttpException('Payment not found', 404);
        }
        if (($existing['status'] ?? '') !== 'PAID') {
            throw new HttpException('Only PAID transactions can be refunded', 400);
        }
        if ((float) $v['refundAmount'] > (float) $existing['amount']) {
            throw new HttpException('Refund amount cannot exceed original paid amount', 400);
        }

        $booking = MongoHelpers::findOne('Booking', ['_id' => $existing['bookingId']]);
        $now = MongoConnection::utcNow();

        MongoConnection::collection('Payment')->updateOne(
            ['_id' => $id],
            [
                '$set' => [
                    'status' => 'REFUNDED',
                    'refundAmount' => (float) $v['refundAmount'],
                    'refundReason' => trim((string) $v['refundReason']),
                    'refundedAt' => $now,
                    'updatedAt' => $now,
                ],
            ]
        );
        MongoConnection::collection('Booking')->updateOne(
            ['_id' => $existing['bookingId']],
            ['$set' => ['paymentStatus' => 'REFUNDED', 'updatedAt' => $now]]
        );
        MongoConnection::collection('Notification')->insertOne([
            '_id' => MongoConnection::generateId(),
            'userId' => $existing['userId'],
            'audience' => 'USER',
            'title' => 'Refund Processed #' . ($booking['bookingNumber'] ?? ''),
            'message' => "₹{$v['refundAmount']} refund initiated ({$v['refundReason']}).",
            'type' => 'PAYOUT',
            'isRead' => false,
            'createdAt' => $now,
        ]);

        AuditService::record('PAYMENT_REFUNDED', 'Payment', $id, $v, $req);

        return Response::json(['payment' => MongoHelpers::findOne('Payment', ['_id' => $id])]);
    }

    public static function payouts(Request $req): Response
    {
        $payouts = MongoHelpers::findAll('PartnerPayout', [], ['sort' => ['createdAt' => -1]]);
        $userMap = MongoHelpers::mapByIds('User', array_column($payouts, 'providerId'), ['_id' => 1, 'name' => 1, 'phone' => 1]);
        $provIds = array_values(array_filter(array_column($payouts, 'providerId')));
        $profs = $provIds !== [] ? MongoHelpers::findAll('ServiceProviderProfile', ['userId' => ['$in' => $provIds]]) : [];
        $profByUser = [];
        foreach ($profs as $pr) {
            $profByUser[$pr['userId']] = [
                'businessName' => $pr['businessName'],
                'upiOrBank' => $pr['upiOrBank'] ?? null,
                'totalEarnings' => $pr['totalEarnings'] ?? 0,
            ];
        }

        foreach ($payouts as &$po) {
            $u = $userMap[$po['providerId'] ?? ''] ?? null;
            if ($u !== null) {
                $u['providerProfile'] = $profByUser[$po['providerId']] ?? null;
            }
            $po['provider'] = $u;
        }
        unset($po);

        return Response::json(['payouts' => $payouts]);
    }

    public static function createPayout(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'providerId' => 'required|string|min:1',
            'amount' => 'required|numeric|min:0.01',
            'periodLabel' => 'required|string|min:2',
            'bookingCount' => 'optional|int|min:0',
            'upiOrBank' => 'optional|string',
            'referenceNo' => 'optional|string',
            'notes' => 'optional|string|max:300',
        ]);

        $now = MongoConnection::utcNow();
        $doc = [
            '_id' => MongoConnection::generateId(),
            'providerId' => (string) $v['providerId'],
            'amount' => (float) $v['amount'],
            'periodLabel' => trim((string) $v['periodLabel']),
            'bookingCount' => isset($v['bookingCount']) ? (int) $v['bookingCount'] : 0,
            'upiOrBank' => !empty($v['upiOrBank']) ? trim((string) $v['upiOrBank']) : null,
            'referenceNo' => !empty($v['referenceNo']) ? trim((string) $v['referenceNo']) : null,
            'status' => 'PENDING',
            'notes' => !empty($v['notes']) ? trim((string) $v['notes']) : null,
            'processedById' => $req->user['id'],
            'paidAt' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('PartnerPayout')->insertOne($doc);
        $payout = MongoConnection::normalizeDocument($doc);
        $payout['provider'] = MongoHelpers::findOne('User', ['_id' => $payout['providerId']], ['projection' => ['name' => 1, 'phone' => 1]]);

        AuditService::record('PAYOUT_CREATED', 'PartnerPayout', $payout['id'], $v, $req);

        return Response::json(['payout' => $payout], 201);
    }

    public static function updatePayout(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $existing = MongoHelpers::findOne('PartnerPayout', ['_id' => $id]);
        if ($existing === null) {
            throw new HttpException('Payout not found', 404);
        }

        $body = $req->body();
        $now = MongoConnection::utcNow();
        $updates = ['processedById' => $req->user['id'], 'updatedAt' => $now];
        if (isset($body['status'])) {
            $updates['status'] = (string) $body['status'];
        }
        if (array_key_exists('referenceNo', $body)) {
            $updates['referenceNo'] = $body['referenceNo'];
        }
        if (array_key_exists('notes', $body)) {
            $updates['notes'] = $body['notes'];
        }
        if (($updates['status'] ?? '') === 'PAID') {
            $updates['paidAt'] = $now;
        }

        MongoConnection::collection('PartnerPayout')->updateOne(['_id' => $id], ['$set' => $updates]);
        $payout = MongoHelpers::findOne('PartnerPayout', ['_id' => $id]);

        if (($updates['status'] ?? '') === 'PAID') {
            MongoConnection::collection('Notification')->insertOne([
                '_id' => MongoConnection::generateId(),
                'userId' => $payout['providerId'],
                'audience' => 'USER',
                'title' => "Payout Settled: ₹{$payout['amount']}",
                'message' => "Settlement for {$payout['periodLabel']} has been marked PAID (Ref: " . ($payout['referenceNo'] ?: 'NEFT/UPI') . ').',
                'type' => 'PAYOUT',
                'isRead' => false,
                'createdAt' => $now,
            ]);
        }

        AuditService::record('PAYOUT_' . ($updates['status'] ?? 'UPDATED'), 'PartnerPayout', $id, $updates, $req);

        return Response::json(['payout' => $payout]);
    }

    public static function coupons(Request $req): Response
    {
        return Response::json(['coupons' => MongoHelpers::findAll('Coupon', [], ['sort' => ['createdAt' => -1]])]);
    }

    public static function createCoupon(Request $req): Response
    {
        $body = $req->body();
        $code = strtoupper(trim((string) ($body['code'] ?? '')));
        $title = trim((string) ($body['title'] ?? ''));
        if ($code === '' || $title === '') {
            throw new HttpException('Coupon code and title are required', 400);
        }
        if (MongoHelpers::findOne('Coupon', ['code' => $code]) !== null) {
            throw new HttpException('A coupon with this code already exists', 409);
        }

        $expiresAt = !empty($body['expiresAt'])
            ? MongoConnection::toUtcDateTime((string) $body['expiresAt'])
            : new UTCDateTime((time() + 60 * 86400) * 1000);

        $doc = [
            '_id' => MongoConnection::generateId(),
            'code' => $code,
            'title' => $title,
            'description' => (string) ($body['description'] ?? $title),
            'discountType' => (string) ($body['discountType'] ?? 'PERCENT'),
            'discountValue' => (float) ($body['discountValue'] ?? 0),
            'minOrderAmount' => (float) ($body['minOrderAmount'] ?? 0),
            'maxDiscount' => !empty($body['maxDiscount']) ? (float) $body['maxDiscount'] : null,
            'usageLimit' => (int) ($body['usageLimit'] ?? 500),
            'usedCount' => 0,
            'expiresAt' => $expiresAt,
            'isActive' => true,
            'createdAt' => MongoConnection::utcNow(),
        ];
        MongoConnection::collection('Coupon')->insertOne($doc);
        $coupon = MongoConnection::normalizeDocument($doc);

        AuditService::record('COUPON_CREATED', 'Coupon', $coupon['id'], ['code' => $code], $req);

        return Response::json(['coupon' => $coupon], 201);
    }

    public static function updateCoupon(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        if (MongoHelpers::findOne('Coupon', ['_id' => $id]) === null) {
            throw new HttpException('Coupon not found', 404);
        }
        $body = $req->body();
        $updates = [];
        foreach (['title', 'description', 'discountType', 'isActive'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $body[$f];
            }
        }
        if (array_key_exists('discountValue', $body)) {
            $updates['discountValue'] = (float) $body['discountValue'];
        }
        if (array_key_exists('minOrderAmount', $body)) {
            $updates['minOrderAmount'] = (float) $body['minOrderAmount'];
        }
        if (array_key_exists('maxDiscount', $body)) {
            $updates['maxDiscount'] = $body['maxDiscount'] ? (float) $body['maxDiscount'] : null;
        }
        if (array_key_exists('usageLimit', $body)) {
            $updates['usageLimit'] = (int) $body['usageLimit'];
        }
        if (!empty($body['expiresAt'])) {
            $updates['expiresAt'] = MongoConnection::toUtcDateTime((string) $body['expiresAt']);
        }
        if ($updates !== []) {
            MongoConnection::collection('Coupon')->updateOne(['_id' => $id], ['$set' => $updates]);
        }

        return Response::json(['coupon' => MongoHelpers::findOne('Coupon', ['_id' => $id])]);
    }

    public static function deleteCoupon(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        MongoConnection::collection('Coupon')->deleteOne(['_id' => $id]);
        return Response::json(['success' => true]);
    }

    public static function revenueReport(Request $req): Response
    {
        $range = trim((string) $req->query('range', 'all'));
        $nowTs = time();
        $sinceTs = match ($range) {
            'daily' => $nowTs - 86400,
            'weekly' => $nowTs - 7 * 86400,
            'monthly' => $nowTs - 30 * 86400,
            default => null,
        };

        $filter = ['status' => ['$ne' => 'CANCELLED']];
        if ($sinceTs !== null) {
            $filter['createdAt'] = ['$gte' => new UTCDateTime($sinceTs * 1000)];
        }

        $bookings = BookingController::enrichBookings(
            MongoHelpers::findAll('Booking', $filter, ['sort' => ['createdAt' => -1]])
        );

        $scrapCount = MongoConnection::collection('ScrapMaterial')->countDocuments(['isActive' => true, 'isPublished' => true]);
        $partnerCount = MongoConnection::collection('PartnerApplication')->countDocuments([]);
        $approvedPartners = MongoConnection::collection('ServiceProviderProfile')->countDocuments(['isApproved' => true]);

        $paidPayouts = MongoHelpers::findAll('PartnerPayout', ['status' => 'PAID'], ['projection' => ['amount' => 1]]);
        $settledPayouts = round(array_sum(array_column($paidPayouts, 'amount')), 2);

        $grossRevenue = 0.0;
        $collectedRevenue = 0.0;
        $completedOrders = 0;
        $scrapOrders = 0;
        $rows = [];

        foreach ($bookings as $b) {
            $total = (float) ($b['totalAmount'] ?? 0);
            $grossRevenue += $total;
            if (($b['paymentStatus'] ?? '') === 'PAID') {
                $collectedRevenue += $total;
            }
            if (($b['status'] ?? '') === 'COMPLETED') {
                $completedOrders++;
            }
            $isScrap = false;
            foreach ($b['items'] ?? [] as $it) {
                if (($it['service']['serviceType'] ?? '') === 'SCRAP') {
                    $isScrap = true;
                    break;
                }
            }
            if ($isScrap) {
                $scrapOrders++;
            }

            $rows[] = [
                'bookingNumber' => $b['bookingNumber'],
                'date' => $b['scheduledDate'],
                'status' => $b['status'],
                'paymentMethod' => $b['paymentMethod'],
                'paymentStatus' => $b['paymentStatus'],
                'subtotal' => $b['subtotal'],
                'discount' => $b['discountAmount'],
                'tax' => $b['taxAmount'],
                'total' => $b['totalAmount'],
                'category' => $b['items'][0]['service']['category']['name'] ?? 'Service',
                'serviceType' => $b['items'][0]['service']['serviceType'] ?? 'STANDARD',
            ];
        }

        $grossRevenue = round($grossRevenue, 2);
        $collectedRevenue = round($collectedRevenue, 2);
        $platformCommission = round($collectedRevenue * 0.15, 2);
        $providerPayouts = round($collectedRevenue * 0.85, 2);
        $count = count($bookings);

        return Response::json([
            'range' => $range,
            'metrics' => [
                'grossRevenue' => $grossRevenue,
                'collectedRevenue' => $collectedRevenue,
                'platformCommission' => $platformCommission,
                'providerPayouts' => $providerPayouts,
                'settledPayouts' => $settledPayouts,
                'totalOrders' => $count,
                'completedOrders' => $completedOrders,
                'scrapOrders' => $scrapOrders,
                'publishedScrapMaterials' => $scrapCount,
                'approvedPartners' => $approvedPartners,
                'partnerApplications' => $partnerCount,
                'avgOrderValue' => $count > 0 ? round($grossRevenue / $count, 2) : 0,
            ],
            'rows' => $rows,
        ]);
    }
}
