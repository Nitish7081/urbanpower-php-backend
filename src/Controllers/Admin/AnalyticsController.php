<?php

declare(strict_types=1);

namespace UrbanPower\Controllers\Admin;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Config\Rbac;
use UrbanPower\Controllers\BookingController;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Services\MongoHelpers;

/**
 * Admin Roles & Dashboard Analytics controller.
 * Mirrors backend/src/routes/admin/index.js.
 */
final class AnalyticsController
{
    public static function roles(Request $req): Response
    {
        return Response::json([
            'roles' => Rbac::ADMIN_ROLES,
            'currentUser' => [
                'id' => $req->user['id'],
                'name' => $req->user['name'],
                'email' => $req->user['email'],
                'adminRole' => $req->user['effectiveAdminRole'],
                'permissions' => $req->user['effectivePermissions'],
            ],
        ]);
    }

    public static function analytics(Request $req): Response
    {
        $todayStr = gmdate('Y-m-d');

        $totalCustomers = MongoConnection::collection('User')->countDocuments(['role' => 'CUSTOMER']);
        $totalProviders = MongoConnection::collection('User')->countDocuments(['role' => 'PROVIDER']);
        $activePartners = MongoConnection::collection('ServiceProviderProfile')->countDocuments(['isApproved' => true, 'isAvailable' => true]);
        $pendingProviders = MongoConnection::collection('ServiceProviderProfile')->countDocuments(['isApproved' => false]);
        $dealerApplications = MongoConnection::collection('PartnerApplication')->countDocuments(['applicantType' => 'DEALER']);
        $pendingPartnerApplications = MongoConnection::collection('PartnerApplication')->countDocuments(['status' => 'PENDING']);
        $totalServices = MongoConnection::collection('Service')->countDocuments([]);
        $scrapMaterialsCount = MongoConnection::collection('ScrapMaterial')->countDocuments(['isActive' => true, 'isPublished' => true]);
        $academyEnrollmentsCount = MongoConnection::collection('CourseEnrollment')->countDocuments([]);

        $bookingsRaw = MongoHelpers::findAll('Booking', [], ['sort' => ['createdAt' => -1]]);
        $bookings = BookingController::enrichBookings($bookingsRaw);

        $paidPayments = MongoHelpers::findAll('Payment', ['status' => 'PAID'], ['projection' => ['amount' => 1]]);
        $totalRevenue = round(array_sum(array_column($paidPayments, 'amount')), 2);

        $recentTxRaw = MongoHelpers::findAll('Payment', [], ['sort' => ['createdAt' => -1], 'limit' => 10]);
        $txBookingMap = MongoHelpers::mapByIds('Booking', array_column($recentTxRaw, 'bookingId'), ['bookingNumber' => 1, 'status' => 1]);
        $txUserMap = MongoHelpers::mapByIds('User', array_column($recentTxRaw, 'userId'), ['name' => 1, 'phone' => 1]);
        foreach ($recentTxRaw as &$tx) {
            $tx['booking'] = $txBookingMap[$tx['bookingId'] ?? ''] ?? null;
            $tx['user'] = $txUserMap[$tx['userId'] ?? ''] ?? null;
        }
        unset($tx);

        $categories = MongoHelpers::findAll('Category', [], ['sort' => ['sortOrder' => 1], 'projection' => ['_id' => 1, 'name' => 1]]);

        $statusCounts = [];
        $categoryRevenue = [];
        $dailyRevenueMap = [];
        $todaysBookings = 0;
        $pendingBookings = 0;
        $completedBookings = 0;
        $scrapPickupRequests = 0;

        foreach ($bookings as $b) {
            $st = (string) ($b['status'] ?? 'PENDING');
            $statusCounts[$st] = ($statusCounts[$st] ?? 0) + 1;
            $createdDate = substr((string) ($b['createdAt'] ?? ''), 0, 10);

            if (($b['scheduledDate'] ?? '') === $todayStr || $createdDate === $todayStr) {
                $todaysBookings++;
            }
            if (in_array($st, ['PENDING', 'CONFIRMED', 'ASSIGNED'], true)) {
                $pendingBookings++;
            }
            if ($st === 'COMPLETED') {
                $completedBookings++;
            }

            $hasScrap = false;
            foreach ($b['items'] ?? [] as $item) {
                if (($item['service']['serviceType'] ?? '') === 'SCRAP') {
                    $hasScrap = true;
                }
                $catName = $item['service']['category']['name'] ?? 'Other';
                $categoryRevenue[$catName] = round(($categoryRevenue[$catName] ?? 0.0) + (float) ($item['totalPrice'] ?? 0), 2);
            }
            if ($hasScrap) {
                $scrapPickupRequests++;
            }

            if ($st !== 'CANCELLED') {
                $dayKey = !empty($b['scheduledDate']) ? (string) $b['scheduledDate'] : $createdDate;
                if (!isset($dailyRevenueMap[$dayKey])) {
                    $dailyRevenueMap[$dayKey] = ['date' => $dayKey, 'revenue' => 0.0, 'bookings' => 0];
                }
                $dailyRevenueMap[$dayKey]['revenue'] = round($dailyRevenueMap[$dayKey]['revenue'] + (float) ($b['totalAmount'] ?? 0), 2);
                $dailyRevenueMap[$dayKey]['bookings']++;
            }
        }

        ksort($dailyRevenueMap);
        $revenueSeries = array_slice(array_values($dailyRevenueMap), -14);

        $categoryBreakdown = [];
        foreach ($categoryRevenue as $name => $rev) {
            $categoryBreakdown[] = ['name' => $name, 'revenue' => $rev];
        }

        $activeBookings = count(array_filter($bookings, static fn ($b) => !in_array($b['status'] ?? '', ['COMPLETED', 'CANCELLED'], true)));

        return Response::json([
            'summary' => [
                'totalRevenue' => $totalRevenue,
                'totalBookings' => count($bookings),
                'todaysBookings' => $todaysBookings,
                'pendingBookings' => $pendingBookings,
                'completedBookings' => $completedBookings,
                'activeBookings' => $activeBookings,
                'totalCustomers' => $totalCustomers,
                'totalProviders' => $totalProviders,
                'activePartners' => $activePartners,
                'pendingProviders' => $pendingProviders,
                'dealerApplications' => $dealerApplications,
                'pendingPartnerApplications' => $pendingPartnerApplications,
                'scrapPickupRequests' => $scrapPickupRequests,
                'scrapMaterialsCount' => $scrapMaterialsCount,
                'academyEnrollmentsCount' => $academyEnrollmentsCount,
                'totalServices' => $totalServices,
            ],
            'statusCounts' => $statusCounts,
            'categoryBreakdown' => $categoryBreakdown,
            'revenueSeries' => $revenueSeries,
            'recentBookings' => array_slice($bookings, 0, 10),
            'recentTransactions' => $recentTxRaw,
            'categories' => $categories,
        ]);
    }
}
