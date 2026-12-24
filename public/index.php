<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Controllers\AddressController;
use UrbanPower\Controllers\Admin\AnalyticsController;
use UrbanPower\Controllers\Admin\CatalogAdminController;
use UrbanPower\Controllers\Admin\ContentSecurityController;
use UrbanPower\Controllers\Admin\FinanceController;
use UrbanPower\Controllers\Admin\OperationsController;
use UrbanPower\Controllers\Admin\ScrapController;
use UrbanPower\Controllers\AuthController;
use UrbanPower\Controllers\BookingController;
use UrbanPower\Controllers\CatalogController;
use UrbanPower\Controllers\ProviderController;
use UrbanPower\Controllers\SupportController;
use UrbanPower\Controllers\V1CompatController;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Router;
use UrbanPower\Middleware\AuthMiddleware;
use UrbanPower\Middleware\CorsMiddleware;
use UrbanPower\Middleware\CsrfMiddleware;
use UrbanPower\Middleware\RateLimitMiddleware;
use UrbanPower\Services\UploadService;

Env::load(dirname(__DIR__));

function buildAppRouter(): Router
{
    $router = new Router();
    $router->use(new CorsMiddleware());
    $router->use(new RateLimitMiddleware());

    // System, Health & SEO
    $router->get('/api/health', static function (Request $req): Response {
        $mongo = MongoConnection::ping();
        $healthy = $mongo['connected'];

        return Response::json([
            'status' => $healthy ? 'ok' : 'degraded',
            'service' => 'Urban Power API (RJ URBANPOWER PVT. LTD.)',
            'runtime' => 'PHP ' . PHP_VERSION,
            'database' => [
                'provider' => 'mongodb',
                'status' => $mongo['status'],
            ],
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        ], $healthy ? 200 : 503);
    });
    $router->get('/robots.txt', [CatalogController::class, 'robotsTxt']);
    $router->get('/sitemap.xml', [CatalogController::class, 'sitemapXml']);
    $router->post('/api/payments/webhook/razorpay', [BookingController::class, 'webhookRazorpay']);

    // Static /uploads fallback (Nginx serves /uploads directly in production)
    $router->get('/uploads/:filename', static function (Request $req): Response {
        $safe = basename((string) $req->param('filename', ''));
        $fullPath = UploadService::uploadDir() . DIRECTORY_SEPARATOR . $safe;
        if ($safe === '' || !is_file($fullPath)) {
            return Response::error('File not found', 404);
        }
        $bytes = file_get_contents($fullPath);
        $detected = is_string($bytes) ? UploadService::detectSafeImage($bytes) : null;
        if (!is_string($bytes) || $detected === null) {
            return Response::error('Invalid file', 404);
        }
        return Response::text($bytes, 200, $detected['mime'])
            ->withHeader('Cache-Control', 'public, max-age=2592000');
    });

    // Auth & OTP
    $authStrictLimiter = new RateLimitMiddleware(900, 25);
    $authLimiter = new RateLimitMiddleware(900, 80);
    $authOnly = [AuthMiddleware::authenticate()];

    $router->get('/api/auth/csrf-token', [AuthController::class, 'csrfToken']);
    $router->post('/api/auth/register', [AuthController::class, 'register'], [$authLimiter]);
    $router->post('/api/auth/login', [AuthController::class, 'login'], [$authStrictLimiter]);
    $router->post('/api/auth/logout', [AuthController::class, 'logout'], $authOnly);
    $router->post('/api/auth/otp/send', [AuthController::class, 'sendOtp'], [$authLimiter]);
    $router->post('/api/auth/otp/verify', [AuthController::class, 'verifyOtp'], [$authLimiter]);
    $router->get('/api/auth/me', [AuthController::class, 'me'], $authOnly);
    $router->patch('/api/auth/profile', [AuthController::class, 'updateProfile'], $authOnly);

    // Addresses
    $router->get('/api/addresses', [AddressController::class, 'list'], $authOnly);
    $router->post('/api/addresses', [AddressController::class, 'create'], $authOnly);
    $router->patch('/api/addresses/:id', [AddressController::class, 'update'], $authOnly);
    $router->delete('/api/addresses/:id', [AddressController::class, 'delete'], $authOnly);

    // Public Catalog
    $router->get('/api/catalog/home', [CatalogController::class, 'home']);
    $router->get('/api/catalog/categories', [CatalogController::class, 'categories']);
    $router->get('/api/catalog/services', [CatalogController::class, 'services']);
    $router->get('/api/catalog/services/:slug', [CatalogController::class, 'serviceBySlug']);
    $router->post('/api/catalog/coupons/validate', [CatalogController::class, 'validateCoupon']);
    $router->get('/api/catalog/scrap-rates', [CatalogController::class, 'scrapRates']);
    $router->post('/api/catalog/scrap-rates/calculate', [CatalogController::class, 'calculateScrapRates']);
    $router->get('/api/catalog/courses', [CatalogController::class, 'courses']);
    $router->post('/api/catalog/courses/:id/enroll', [CatalogController::class, 'enrollCourse']);
    $router->get('/api/catalog/gallery', [CatalogController::class, 'gallery']);
    $router->get('/api/catalog/faqs', [CatalogController::class, 'faqs']);
    $router->get('/api/catalog/cms', [CatalogController::class, 'cms']);
    $router->post('/api/catalog/contact', [CatalogController::class, 'contact']);
    $router->post('/api/catalog/partner-applications', [CatalogController::class, 'partnerApplication']);

    // Bookings
    $router->post('/api/bookings/preview', [BookingController::class, 'preview'], $authOnly);
    $router->post('/api/bookings', [BookingController::class, 'create'], $authOnly);
    $router->post('/api/bookings/:id/verify-payment', [BookingController::class, 'verifyPayment'], $authOnly);
    $router->get('/api/bookings/my', [BookingController::class, 'myBookings'], $authOnly);
    $router->get('/api/bookings/:id', [BookingController::class, 'getById'], $authOnly);
    $router->post('/api/bookings/:id/cancel', [BookingController::class, 'cancel'], $authOnly);
    $router->post('/api/bookings/:id/review', [BookingController::class, 'review'], $authOnly);

    // Provider
    $providerOnly = [AuthMiddleware::authenticate(), AuthMiddleware::requireRole('PROVIDER')];
    $router->post('/api/provider/register', [ProviderController::class, 'register'], [AuthMiddleware::optionalAuth()]);
    $router->get('/api/provider/dashboard', [ProviderController::class, 'dashboard'], $providerOnly);
    $router->patch('/api/provider/profile', [ProviderController::class, 'updateProfile'], $providerOnly);
    $router->get('/api/provider/jobs', [ProviderController::class, 'jobs'], $providerOnly);
    $router->post('/api/provider/jobs/:id/accept', [ProviderController::class, 'acceptJob'], $providerOnly);
    $router->post('/api/provider/jobs/:id/reject', [ProviderController::class, 'rejectJob'], $providerOnly);
    $router->patch('/api/provider/jobs/:id/status', [ProviderController::class, 'updateJobStatus'], $providerOnly);

    // Support & Notifications
    $router->get('/api/support/tickets', [SupportController::class, 'listTickets'], $authOnly);
    $router->post('/api/support/tickets', [SupportController::class, 'createTicket'], $authOnly);
    $router->get('/api/support/notifications', [SupportController::class, 'listNotifications'], $authOnly);
    $router->patch('/api/support/notifications/:id/read', [SupportController::class, 'markNotificationRead'], $authOnly);

    // Android Compatibility (/api/v1)
    $router->post('/api/v1/auth/send-otp', [V1CompatController::class, 'sendOtp'], [$authLimiter]);
    $router->post('/api/v1/auth/verify-otp', [V1CompatController::class, 'verifyOtp'], [$authLimiter]);
    $router->post('/api/v1/auth/login', [V1CompatController::class, 'login'], [$authLimiter]);
    $router->get('/api/v1/addresses', [V1CompatController::class, 'addresses'], $authOnly);
    $router->get('/api/v1/scrap-rates', [V1CompatController::class, 'scrapRates']);
    $router->get('/api/v1/bookings/available-dates', [V1CompatController::class, 'availableDates']);
    $router->get('/api/v1/bookings/available-timeslots', [V1CompatController::class, 'availableTimeslots']);
    $router->post('/api/v1/payments/create-order', [V1CompatController::class, 'createOrder'], $authOnly);
    $router->post('/api/v1/payments/verify', [V1CompatController::class, 'verifyPayment'], $authOnly);
    $adminOnly = [AuthMiddleware::authenticate(), AuthMiddleware::requireRole('ADMIN')];
    $router->get('/api/v1/admin/orders/statistics', [V1CompatController::class, 'adminOrderStatistics'], $adminOnly);
    $router->get('/api/v1/admin/orders', [V1CompatController::class, 'adminOrders'], $adminOnly);

    // Admin Command Center (/api/admin)
    $adm = static fn (string $perm): array => [
        AuthMiddleware::authenticate(),
        AuthMiddleware::requireRole('ADMIN'),
        CsrfMiddleware::verifyIfCookiePresent(),
        AuthMiddleware::requirePermission($perm),
    ];

    $router->get('/api/admin/roles', [AnalyticsController::class, 'roles'], [
        AuthMiddleware::authenticate(),
        AuthMiddleware::requireRole('ADMIN'),
        CsrfMiddleware::verifyIfCookiePresent(),
    ]);
    $router->get('/api/admin/analytics', [AnalyticsController::class, 'analytics'], $adm('analytics:read'));

    // Operations
    $router->get('/api/admin/customers', [OperationsController::class, 'customers'], $adm('customers:read'));
    $router->get('/api/admin/customers/:id', [OperationsController::class, 'customerDetail'], $adm('customers:read'));
    $router->patch('/api/admin/customers/:id/toggle-block', [OperationsController::class, 'toggleCustomerBlock'], $adm('customers:write'));
    $router->get('/api/admin/bookings', [OperationsController::class, 'bookings'], $adm('bookings:read'));
    $router->patch('/api/admin/bookings/:id', [OperationsController::class, 'updateBooking'], $adm('bookings:write'));
    $router->get('/api/admin/providers', [OperationsController::class, 'providers'], $adm('providers:read'));
    $router->patch('/api/admin/providers/:id/approval', [OperationsController::class, 'updateProviderApproval'], $adm('providers:write'));
    $router->get('/api/admin/partner-applications', [OperationsController::class, 'partnerApplications'], $adm('partners:read'));
    $router->patch('/api/admin/partner-applications/:id', [OperationsController::class, 'reviewPartnerApplication'], $adm('partners:write'));
    $router->get('/api/admin/tickets', [OperationsController::class, 'tickets'], $adm('tickets:read'));
    $router->patch('/api/admin/tickets/:id', [OperationsController::class, 'updateTicket'], $adm('tickets:write'));

    // Scrap Engine
    $router->get('/api/admin/scrap/categories', [ScrapController::class, 'categories'], $adm('scrap:read'));
    $router->post('/api/admin/scrap/categories', [ScrapController::class, 'createCategory'], $adm('scrap:write'));
    $router->patch('/api/admin/scrap/categories/:id', [ScrapController::class, 'updateCategory'], $adm('scrap:write'));
    $router->delete('/api/admin/scrap/categories/:id', [ScrapController::class, 'deleteCategory'], $adm('scrap:write'));
    $router->get('/api/admin/scrap/materials', [ScrapController::class, 'materials'], $adm('scrap:read'));
    $router->post('/api/admin/scrap/materials', [ScrapController::class, 'createMaterial'], $adm('scrap:write'));
    $router->patch('/api/admin/scrap/materials/:id', [ScrapController::class, 'updateMaterial'], $adm('scrap:write'));
    $router->patch('/api/admin/scrap/materials/:id/rate', [ScrapController::class, 'updateMaterialRate'], $adm('scrap:write'));
    $router->post('/api/admin/scrap/bulk-update', [ScrapController::class, 'bulkUpdateRates'], $adm('scrap:write'));
    $router->delete('/api/admin/scrap/materials/:id', [ScrapController::class, 'deleteMaterial'], $adm('scrap:write'));
    $router->get('/api/admin/scrap/history', [ScrapController::class, 'history'], $adm('scrap:read'));

    // Catalog, Services, Academy & Reviews
    $router->get('/api/admin/categories', [CatalogAdminController::class, 'categories'], $adm('categories:read'));
    $router->post('/api/admin/categories', [CatalogAdminController::class, 'createCategory'], $adm('categories:write'));
    $router->patch('/api/admin/categories/:id', [CatalogAdminController::class, 'updateCategory'], $adm('categories:write'));
    $router->delete('/api/admin/categories/:id', [CatalogAdminController::class, 'deleteCategory'], $adm('categories:write'));
    $router->post('/api/admin/categories/:id/subcategories', [CatalogAdminController::class, 'createSubcategory'], $adm('categories:write'));
    $router->get('/api/admin/services', [CatalogAdminController::class, 'services'], $adm('services:read'));
    $router->post('/api/admin/services', [CatalogAdminController::class, 'createService'], $adm('services:write'));
    $router->patch('/api/admin/services/:id', [CatalogAdminController::class, 'updateService'], $adm('services:write'));
    $router->delete('/api/admin/services/:id', [CatalogAdminController::class, 'deleteService'], $adm('services:write'));
    $router->get('/api/admin/academy/courses', [CatalogAdminController::class, 'courses'], $adm('academy:read'));
    $router->post('/api/admin/academy/courses', [CatalogAdminController::class, 'createCourse'], $adm('academy:write'));
    $router->patch('/api/admin/academy/courses/:id', [CatalogAdminController::class, 'updateCourse'], $adm('academy:write'));
    $router->delete('/api/admin/academy/courses/:id', [CatalogAdminController::class, 'deleteCourse'], $adm('academy:write'));
    $router->get('/api/admin/academy/enrollments', [CatalogAdminController::class, 'enrollments'], $adm('academy:read'));
    $router->patch('/api/admin/academy/enrollments/:id', [CatalogAdminController::class, 'updateEnrollment'], $adm('academy:write'));
    $router->get('/api/admin/reviews', [CatalogAdminController::class, 'reviews'], $adm('reviews:read'));
    $router->patch('/api/admin/reviews/:id', [CatalogAdminController::class, 'updateReview'], $adm('reviews:write'));
    $router->delete('/api/admin/reviews/:id', [CatalogAdminController::class, 'deleteReview'], $adm('reviews:write'));

    // Finance & Reports
    $router->get('/api/admin/payments', [FinanceController::class, 'payments'], $adm('payments:read'));
    $router->patch('/api/admin/payments/:id', [FinanceController::class, 'updatePayment'], $adm('payments:write'));
    $router->post('/api/admin/payments/:id/refund', [FinanceController::class, 'refundPayment'], $adm('payments:write'));
    $router->get('/api/admin/payouts', [FinanceController::class, 'payouts'], $adm('payouts:read'));
    $router->post('/api/admin/payouts', [FinanceController::class, 'createPayout'], $adm('payouts:write'));
    $router->patch('/api/admin/payouts/:id', [FinanceController::class, 'updatePayout'], $adm('payouts:write'));
    $router->get('/api/admin/coupons', [FinanceController::class, 'coupons'], $adm('coupons:read'));
    $router->post('/api/admin/coupons', [FinanceController::class, 'createCoupon'], $adm('coupons:write'));
    $router->patch('/api/admin/coupons/:id', [FinanceController::class, 'updateCoupon'], $adm('coupons:write'));
    $router->delete('/api/admin/coupons/:id', [FinanceController::class, 'deleteCoupon'], $adm('coupons:write'));
    $router->get('/api/admin/reports/revenue', [FinanceController::class, 'revenueReport'], $adm('reports:read'));

    // CMS, Media & Security
    $router->get('/api/admin/banners', [ContentSecurityController::class, 'banners'], $adm('banners:read'));
    $router->post('/api/admin/banners', [ContentSecurityController::class, 'createBanner'], $adm('banners:write'));
    $router->patch('/api/admin/banners/:id', [ContentSecurityController::class, 'updateBanner'], $adm('banners:write'));
    $router->delete('/api/admin/banners/:id', [ContentSecurityController::class, 'deleteBanner'], $adm('banners:write'));
    $router->get('/api/admin/cms', [ContentSecurityController::class, 'cms'], $adm('cms:read'));
    $router->put('/api/admin/cms', [ContentSecurityController::class, 'upsertCms'], $adm('cms:write'));
    $router->get('/api/admin/faqs', [ContentSecurityController::class, 'faqs'], $adm('faqs:read'));
    $router->post('/api/admin/faqs', [ContentSecurityController::class, 'createFaq'], $adm('faqs:write'));
    $router->patch('/api/admin/faqs/:id', [ContentSecurityController::class, 'updateFaq'], $adm('faqs:write'));
    $router->delete('/api/admin/faqs/:id', [ContentSecurityController::class, 'deleteFaq'], $adm('faqs:write'));
    $router->get('/api/admin/gallery', [ContentSecurityController::class, 'gallery'], $adm('gallery:read'));
    $router->post('/api/admin/gallery', [ContentSecurityController::class, 'createGallery'], $adm('gallery:write'));
    $router->patch('/api/admin/gallery/:id', [ContentSecurityController::class, 'updateGallery'], $adm('gallery:write'));
    $router->delete('/api/admin/gallery/:id', [ContentSecurityController::class, 'deleteGallery'], $adm('gallery:write'));
    $router->get('/api/admin/inquiries', [ContentSecurityController::class, 'inquiries'], $adm('inquiries:read'));
    $router->patch('/api/admin/inquiries/:id', [ContentSecurityController::class, 'updateInquiry'], $adm('inquiries:write'));
    $router->get('/api/admin/notifications', [ContentSecurityController::class, 'notifications'], $adm('notifications:read'));
    $router->post('/api/admin/notifications', [ContentSecurityController::class, 'createNotification'], $adm('notifications:write'));
    $router->post('/api/admin/uploads', [ContentSecurityController::class, 'upload'], $adm('uploads:write'));
    $router->get('/api/admin/settings', [ContentSecurityController::class, 'settings'], $adm('analytics:read'));
    $router->put('/api/admin/settings', [ContentSecurityController::class, 'updateSettings'], $adm('*'));
    $router->get('/api/admin/users', [ContentSecurityController::class, 'adminUsers'], $adm('*'));
    $router->post('/api/admin/users', [ContentSecurityController::class, 'createAdminUser'], $adm('*'));
    $router->patch('/api/admin/users/:id', [ContentSecurityController::class, 'updateAdminUser'], $adm('*'));
    $router->get('/api/admin/sessions', [ContentSecurityController::class, 'sessions'], $adm('*'));
    $router->delete('/api/admin/sessions/:id', [ContentSecurityController::class, 'revokeSession'], $adm('*'));
    $router->get('/api/admin/audit-logs', [ContentSecurityController::class, 'auditLogs'], $adm('*'));
    $router->get('/api/admin/backups', [ContentSecurityController::class, 'listBackups'], $adm('*'));
    $router->post('/api/admin/backups', [ContentSecurityController::class, 'createBackup'], $adm('*'));
    $router->get('/api/admin/backups/:filename/download', [ContentSecurityController::class, 'downloadBackup'], $adm('*'));

    return $router;
}

if (PHP_SAPI !== 'cli' || basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'index.php') {
    $router = buildAppRouter();
    $request = Request::fromGlobals();
    $response = $router->dispatch($request);
    $response->send();
}
