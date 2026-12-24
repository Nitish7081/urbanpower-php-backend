<?php

declare(strict_types=1);

namespace UrbanPower\Controllers\Admin;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Controllers\BookingController;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Services\AuditService;
use UrbanPower\Services\MongoHelpers;

/**
 * Admin Operations: Customers, Bookings, Providers, Partner Applications, Support Tickets.
 * Mirrors backend/src/routes/admin/operations.js.
 */
final class OperationsController
{
    public static function customers(Request $req): Response
    {
        $q = trim((string) $req->query('q', ''));
        $status = trim((string) $req->query('status', ''));
        $page = max(1, (int) $req->query('page', 1));
        $limit = min(100, max(1, (int) $req->query('limit', 50)));

        $filter = ['role' => 'CUSTOMER'];
        if ($status === 'BLOCKED') {
            $filter['isBlocked'] = true;
        } elseif ($status === 'ACTIVE') {
            $filter['isBlocked'] = false;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $filter['$or'] = [
                ['name' => $regex],
                ['email' => $regex],
                ['phone' => $regex],
                ['city' => $regex],
            ];
        }

        $total = MongoConnection::collection('User')->countDocuments($filter);
        $customers = MongoHelpers::findAll('User', $filter, [
            'skip' => ($page - 1) * $limit,
            'limit' => $limit,
            'sort' => ['createdAt' => -1],
            'projection' => [
                '_id' => 1, 'name' => 1, 'email' => 1, 'phone' => 1, 'city' => 1,
                'isBlocked' => 1, 'isPhoneVerified' => 1, 'lastLoginAt' => 1, 'createdAt' => 1,
            ],
        ]);

        foreach ($customers as &$c) {
            $c['_count'] = [
                'customerBookings' => MongoConnection::collection('Booking')->countDocuments(['customerId' => $c['id']]),
            ];
        }
        unset($c);

        return Response::json([
            'customers' => $customers,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    public static function customerDetail(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $customer = MongoHelpers::findOne('User', ['_id' => $id], [
            'projection' => [
                '_id' => 1, 'name' => 1, 'email' => 1, 'phone' => 1, 'role' => 1,
                'city' => 1, 'isBlocked' => 1, 'isPhoneVerified' => 1, 'lastLoginAt' => 1, 'createdAt' => 1,
            ],
        ]);

        if ($customer === null || ($customer['role'] ?? '') !== 'CUSTOMER') {
            throw new HttpException('Customer not found', 404);
        }

        $customer['addresses'] = MongoHelpers::findAll('Address', ['userId' => $id], ['sort' => ['createdAt' => -1]]);
        $bookingsRaw = MongoHelpers::findAll('Booking', ['customerId' => $id], ['sort' => ['createdAt' => -1], 'limit' => 30]);
        $customer['customerBookings'] = BookingController::enrichBookings($bookingsRaw);
        $customer['supportTickets'] = MongoHelpers::findAll('SupportTicket', ['userId' => $id], ['sort' => ['createdAt' => -1], 'limit' => 10]);

        return Response::json(['customer' => $customer]);
    }

    public static function toggleCustomerBlock(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $user = MongoHelpers::findOne('User', ['_id' => $id]);
        if ($user === null || ($user['role'] ?? '') !== 'CUSTOMER') {
            throw new HttpException('Customer not found', 404);
        }

        $nextBlocked = empty($user['isBlocked']);
        MongoConnection::collection('User')->updateOne(
            ['_id' => $id],
            ['$set' => ['isBlocked' => $nextBlocked, 'updatedAt' => MongoConnection::utcNow()]]
        );

        AuditService::record(
            $nextBlocked ? 'CUSTOMER_BLOCKED' : 'CUSTOMER_UNBLOCKED',
            'User',
            $id,
            ['name' => $user['name']],
            $req
        );

        return Response::json([
            'customer' => ['id' => $id, 'name' => $user['name'], 'isBlocked' => $nextBlocked],
        ]);
    }

    public static function bookings(Request $req): Response
    {
        $status = trim((string) $req->query('status', ''));
        $serviceType = trim((string) $req->query('serviceType', ''));
        $q = trim((string) $req->query('q', ''));
        $dateFrom = trim((string) $req->query('dateFrom', ''));
        $dateTo = trim((string) $req->query('dateTo', ''));

        $filter = [];
        if ($status !== '' && $status !== 'ALL') {
            $filter['status'] = $status;
        }
        if ($dateFrom !== '' || $dateTo !== '') {
            $range = [];
            if ($dateFrom !== '') {
                $range['$gte'] = $dateFrom;
            }
            if ($dateTo !== '') {
                $range['$lte'] = $dateTo;
            }
            $filter['scheduledDate'] = $range;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $custIds = array_column(MongoHelpers::findAll('User', [
                '$or' => [['name' => $regex], ['phone' => $regex]],
            ], ['projection' => ['_id' => 1]]), 'id');
            $or = [['bookingNumber' => $regex]];
            if ($custIds !== []) {
                $or[] = ['customerId' => ['$in' => $custIds]];
            }
            $filter['$or'] = $or;
        }

        $bookings = BookingController::enrichBookings(
            MongoHelpers::findAll('Booking', $filter, ['sort' => ['createdAt' => -1], 'limit' => 200])
        );

        if ($serviceType !== '' && $serviceType !== 'ALL') {
            $bookings = array_values(array_filter($bookings, static function (array $b) use ($serviceType): bool {
                foreach ($b['items'] ?? [] as $item) {
                    if (($item['service']['serviceType'] ?? '') === $serviceType) {
                        return true;
                    }
                }
                return false;
            }));
        }

        foreach ($bookings as &$b) {
            $b['address'] = MongoHelpers::safeJsonParse($b['addressSnapshot'] ?? '{}', []);
        }
        unset($b);

        return Response::json(['bookings' => $bookings]);
    }

    public static function updateBooking(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $v = Validator::validate($req->body(), [
            'status' => 'optional|in:PENDING,CONFIRMED,ASSIGNED,ON_THE_WAY,IN_PROGRESS,COMPLETED,CANCELLED',
            'providerId' => 'optional|nullable|string',
            'cancellationReason' => 'optional|string|max:400',
        ]);

        $existing = MongoHelpers::findOne('Booking', ['_id' => $id]);
        if ($existing === null) {
            throw new HttpException('Booking not found', 404);
        }

        $now = MongoConnection::utcNow();
        $updates = ['updatedAt' => $now];
        if (!empty($v['status'])) {
            $updates['status'] = $v['status'];
        }
        if (array_key_exists('providerId', $v)) {
            $pid = !empty($v['providerId']) ? (string) $v['providerId'] : null;
            $updates['providerId'] = $pid;
            if ($pid !== null && empty($v['status'])) {
                $updates['status'] = 'ASSIGNED';
            }
        }
        if (!empty($v['cancellationReason'])) {
            $updates['cancellationReason'] = trim((string) $v['cancellationReason']);
        }

        if (($v['status'] ?? '') === 'CANCELLED' && ($existing['paymentStatus'] ?? '') === 'PAID') {
            $updates['paymentStatus'] = 'REFUNDED';
            MongoConnection::collection('Payment')->updateOne(
                ['bookingId' => $id],
                [
                    '$set' => [
                        'status' => 'REFUNDED',
                        'refundAmount' => (float) ($existing['totalAmount'] ?? 0),
                        'refundReason' => !empty($v['cancellationReason']) ? trim((string) $v['cancellationReason']) : 'Cancelled by Admin',
                        'refundedAt' => $now,
                        'updatedAt' => $now,
                    ],
                ]
            );
        }

        MongoConnection::collection('Booking')->updateOne(['_id' => $id], ['$set' => $updates]);
        $updated = BookingController::enrichBookings([MongoHelpers::findOne('Booking', ['_id' => $id])])[0];

        if (!empty($updates['providerId']) && $updates['providerId'] !== ($existing['providerId'] ?? null)) {
            MongoConnection::collection('Notification')->insertOne([
                '_id' => MongoConnection::generateId(),
                'userId' => $existing['customerId'],
                'audience' => 'USER',
                'title' => 'Partner Assigned #' . $existing['bookingNumber'],
                'message' => ($updated['provider']['name'] ?? 'A certified Urban Power partner') . ' has been assigned to your booking.',
                'type' => 'BOOKING',
                'isRead' => false,
                'createdAt' => $now,
            ]);
        }

        AuditService::record(
            'BOOKING_UPDATED',
            'Booking',
            $id,
            ['bookingNumber' => $updated['bookingNumber'], 'status' => $updated['status'], 'providerId' => $updated['providerId'] ?? null],
            $req
        );

        return Response::json(['booking' => $updated]);
    }

    public static function providers(Request $req): Response
    {
        $providers = MongoHelpers::findAll('ServiceProviderProfile', [], ['sort' => ['createdAt' => -1]]);
        $userMap = MongoHelpers::mapByIds('User', array_column($providers, 'userId'), [
            '_id' => 1, 'name' => 1, 'email' => 1, 'phone' => 1, 'isBlocked' => 1, 'createdAt' => 1,
        ]);

        foreach ($providers as &$p) {
            $p['user'] = $userMap[$p['userId'] ?? ''] ?? null;
            $p['serviceAreas'] = MongoHelpers::safeJsonParse($p['serviceAreas'] ?? '[]', []);
            $p['categoryIds'] = MongoHelpers::safeJsonParse($p['categoryIds'] ?? '[]', []);
        }
        unset($p);

        return Response::json(['providers' => $providers]);
    }

    public static function updateProviderApproval(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow()];
        $auditDetails = [];

        if (isset($body['isApproved']) && is_bool($body['isApproved'])) {
            $updates['isApproved'] = $body['isApproved'];
            $auditDetails['isApproved'] = $body['isApproved'];
        }
        if (isset($body['isAvailable']) && is_bool($body['isAvailable'])) {
            $updates['isAvailable'] = $body['isAvailable'];
            $auditDetails['isAvailable'] = $body['isAvailable'];
        }

        $provider = MongoHelpers::findOne('ServiceProviderProfile', ['_id' => $id]);
        if ($provider === null) {
            throw new HttpException('Provider profile not found', 404);
        }

        MongoConnection::collection('ServiceProviderProfile')->updateOne(['_id' => $id], ['$set' => $updates]);
        $updated = MongoHelpers::findOne('ServiceProviderProfile', ['_id' => $id]);

        if (isset($updates['isApproved'])) {
            MongoConnection::collection('Notification')->insertOne([
                '_id' => MongoConnection::generateId(),
                'userId' => $updated['userId'],
                'audience' => 'USER',
                'title' => $updates['isApproved'] ? 'Provider Account Approved!' : 'Provider Verification Paused',
                'message' => $updates['isApproved']
                    ? 'Your KYC is verified. You can now accept incoming bookings from your Partner Panel.'
                    : 'Admin paused your provider verification. Please update your details or contact support.',
                'type' => 'SYSTEM',
                'isRead' => false,
                'createdAt' => MongoConnection::utcNow(),
            ]);
        }

        AuditService::record(
            !empty($updates['isApproved']) ? 'PROVIDER_APPROVED' : 'PROVIDER_UPDATED',
            'ServiceProviderProfile',
            $id,
            $auditDetails,
            $req
        );

        return Response::json(['provider' => $updated]);
    }

    public static function partnerApplications(Request $req): Response
    {
        $applicantType = trim((string) $req->query('applicantType', ''));
        $status = trim((string) $req->query('status', ''));
        $q = trim((string) $req->query('q', ''));

        $filter = [];
        if ($applicantType !== '' && $applicantType !== 'ALL') {
            $filter['applicantType'] = $applicantType;
        }
        if ($status !== '' && $status !== 'ALL') {
            $filter['status'] = $status;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $filter['$or'] = [
                ['fullName' => $regex],
                ['businessName' => $regex],
                ['phone' => $regex],
                ['city' => $regex],
            ];
        }

        return Response::json([
            'applications' => MongoHelpers::findAll('PartnerApplication', $filter, ['sort' => ['createdAt' => -1]]),
        ]);
    }

    public static function reviewPartnerApplication(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $v = Validator::validate($req->body(), [
            'status' => 'required|in:PENDING,UNDER_REVIEW,APPROVED,REJECTED',
            'reviewNotes' => 'optional|nullable|string|max:500',
        ]);

        if (MongoHelpers::findOne('PartnerApplication', ['_id' => $id]) === null) {
            throw new HttpException('Partner application not found', 404);
        }

        MongoConnection::collection('PartnerApplication')->updateOne(
            ['_id' => $id],
            [
                '$set' => [
                    'status' => $v['status'],
                    'reviewNotes' => !empty($v['reviewNotes']) ? trim((string) $v['reviewNotes']) : null,
                    'reviewedById' => $req->user['id'],
                    'updatedAt' => MongoConnection::utcNow(),
                ],
            ]
        );

        $app = MongoHelpers::findOne('PartnerApplication', ['_id' => $id]);
        AuditService::record(
            'PARTNER_APPLICATION_' . $v['status'],
            'PartnerApplication',
            $id,
            ['applicantType' => $app['applicantType'], 'businessName' => $app['businessName']],
            $req
        );

        return Response::json(['application' => $app]);
    }

    public static function tickets(Request $req): Response
    {
        $tickets = MongoHelpers::findAll('SupportTicket', [], ['sort' => ['createdAt' => -1]]);
        $userMap = MongoHelpers::mapByIds('User', array_column($tickets, 'userId'), ['name' => 1, 'email' => 1, 'phone' => 1]);
        foreach ($tickets as &$t) {
            $t['user'] = $userMap[$t['userId'] ?? ''] ?? null;
        }
        unset($t);

        return Response::json(['tickets' => $tickets]);
    }

    public static function updateTicket(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow()];
        if (isset($body['status'])) {
            $updates['status'] = (string) $body['status'];
        }
        if (array_key_exists('adminReply', $body)) {
            $updates['adminReply'] = $body['adminReply'];
        }

        if (MongoHelpers::findOne('SupportTicket', ['_id' => $id]) === null) {
            throw new HttpException('Support ticket not found', 404);
        }

        MongoConnection::collection('SupportTicket')->updateOne(['_id' => $id], ['$set' => $updates]);
        $ticket = MongoHelpers::findOne('SupportTicket', ['_id' => $id]);

        AuditService::record('SUPPORT_TICKET_UPDATED', 'SupportTicket', $id, ['status' => $ticket['status']], $req);

        return Response::json(['ticket' => $ticket]);
    }
}
