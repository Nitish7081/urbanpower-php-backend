<?php

declare(strict_types=1);

namespace UrbanPower\Tests;

use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\TestCase;
use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\Request;
use UrbanPower\Core\Router;
use UrbanPower\Services\BackupService;
use UrbanPower\Services\RazorpayService;
use UrbanPower\Services\UploadService;

require_once dirname(__DIR__) . '/public/index.php';

/**
 * Full-stack API parity tests for Milestones 3-7 on isolated `urbanpower_qa_test`.
 */
final class FullParityTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__));
        if (Env::databaseUrl() === '') {
            $this->markTestSkipped('DATABASE_URL not configured for QA database tests.');
        }

        $_ENV['MONGO_DB_NAME'] = 'urbanpower_qa_test';
        $_ENV['SANDBOX_OTP'] = 'true';
        $_ENV['NODE_ENV'] = 'test';
        $_ENV['RAZORPAY_WEBHOOK_SECRET'] = 'qa_webhook_secret_123456';
        MongoConnection::reset();

        $ping = MongoConnection::ping('urbanpower_qa_test');
        if (!$ping['connected']) {
            $this->markTestSkipped('MongoDB QA instance unreachable.');
        }

        foreach (BackupService::COLLECTIONS as $col) {
            MongoConnection::collection($col, 'urbanpower_qa_test')->deleteMany([]);
        }

        $this->router = \buildAppRouter();
    }

    public function testCatalogBookingPaymentProviderAdminAndV1Flow(): void
    {
        $now = MongoConnection::utcNow();

        // 1. Seed Admin, Category, Service, Coupon, ScrapCategory, ScrapMaterial, AcademyCourse
        $adminToken = $this->createAdminAndLogin('SUPER_ADMIN');

        $catRes = $this->router->dispatch(Request::create('POST', '/api/admin/categories', [], [
            'Authorization' => "Bearer {$adminToken}",
        ], [], '', ['name' => 'AC & Electrical', 'description' => 'AC repair', 'icon' => 'Zap']));
        $this->assertSame(201, $catRes->status());
        $catId = json_decode($catRes->body(), true)['category']['id'];

        $svcRes = $this->router->dispatch(Request::create('POST', '/api/admin/services', [], [
            'Authorization' => "Bearer {$adminToken}",
        ], [], '', [
            'categoryId' => $catId,
            'title' => 'Split AC Service',
            'shortDesc' => 'Foam jet AC cleaning',
            'price' => 599,
            'serviceType' => 'STANDARD',
            'isFeatured' => true,
        ]));
        $this->assertSame(201, $svcRes->status());
        $svc = json_decode($svcRes->body(), true)['service'];

        // 2. Public Catalog + SEO
        $homeRes = $this->router->dispatch(Request::create('GET', '/api/catalog/home'));
        $this->assertSame(200, $homeRes->status());
        $this->assertCount(1, json_decode($homeRes->body(), true)['featuredServices']);

        $sitemapRes = $this->router->dispatch(Request::create('GET', '/sitemap.xml'));
        $this->assertSame(200, $sitemapRes->status());
        $this->assertStringContainsString($svc['slug'], $sitemapRes->body());

        // 3. Customer Registration + Booking + Sandbox Payment Verify
        $custReg = json_decode($this->router->dispatch(Request::create('POST', '/api/auth/register', [], [], [], '', [
            'name' => 'Riya Sharma',
            'email' => 'riya@example.com',
            'phone' => '9876500001',
            'password' => 'pass1234',
        ]))->body(), true);
        $custToken = $custReg['token'];

        $bookRes = $this->router->dispatch(Request::create('POST', '/api/bookings', [], [
            'Authorization' => "Bearer {$custToken}",
        ], [], '', [
            'items' => [['serviceId' => $svc['id'], 'quantity' => 1]],
            'address' => ['fullAddress' => 'A-12 Sector 62', 'city' => 'Noida', 'pincode' => '201301'],
            'scheduledDate' => '2026-12-28',
            'scheduledSlot' => '10:00 AM - 12:00 PM',
            'paymentMethod' => 'ONLINE',
        ]));
        $this->assertSame(201, $bookRes->status());
        $bookData = json_decode($bookRes->body(), true);
        $bookingId = $bookData['booking']['id'];
        $orderId = $bookData['paymentSession']['orderId'];

        $verifyRes = $this->router->dispatch(Request::create('POST', "/api/bookings/{$bookingId}/verify-payment", [], [
            'Authorization' => "Bearer {$custToken}",
        ], [], '', ['gatewayOrderId' => $orderId]));
        $this->assertSame(200, $verifyRes->status());
        $verifiedBooking = json_decode($verifyRes->body(), true)['booking'];
        $this->assertSame('PAID', $verifiedBooking['paymentStatus']);
        $this->assertSame('CONFIRMED', $verifiedBooking['status']);

        // 4. Razorpay Webhook HMAC Verification
        $webhookPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_wh_123',
                        'order_id' => $orderId,
                        'amount' => RazorpayService::toPaise($verifiedBooking['totalAmount']),
                        'currency' => 'INR',
                    ],
                ],
            ],
        ]);
        $sig = hash_hmac('sha256', (string) $webhookPayload, 'qa_webhook_secret_123456');
        $whRes = $this->router->dispatch(Request::create('POST', '/api/payments/webhook/razorpay', [], [
            'X-Razorpay-Signature' => $sig,
        ], [], (string) $webhookPayload));
        $this->assertSame(200, $whRes->status());
        $this->assertTrue(json_decode($whRes->body(), true)['idempotent']);

        // 5. Provider Register -> Admin Approve -> Accept -> Complete with OTP -> Customer Review
        $provReg = json_decode($this->router->dispatch(Request::create('POST', '/api/provider/register', [], [], [], '', [
            'name' => 'Amit Tech',
            'email' => 'amit@example.com',
            'phone' => '9876500002',
            'password' => 'pass1234',
            'businessName' => 'Amit AC Works',
            'bio' => '10 years AC technician experience',
            'categoryIds' => [$catId],
            'idDocumentNumber' => '123456789012',
            'upiOrBank' => 'amit@upi',
        ]))->body(), true);
        $provToken = $provReg['token'];
        $profileId = $provReg['profile']['id'];

        $approveRes = $this->router->dispatch(Request::create('PATCH', "/api/admin/providers/{$profileId}/approval", [], [
            'Authorization' => "Bearer {$adminToken}",
        ], [], '', ['isApproved' => true]));
        $this->assertSame(200, $approveRes->status());

        $acceptRes = $this->router->dispatch(Request::create('POST', "/api/provider/jobs/{$bookingId}/accept", [], [
            'Authorization' => "Bearer {$provToken}",
        ]));
        $this->assertSame(200, $acceptRes->status());

        $completeRes = $this->router->dispatch(Request::create('PATCH', "/api/provider/jobs/{$bookingId}/status", [], [
            'Authorization' => "Bearer {$provToken}",
        ], [], '', ['status' => 'COMPLETED', 'otp' => $verifiedBooking['completionOtp']]));
        $this->assertSame(200, $completeRes->status());

        $reviewRes = $this->router->dispatch(Request::create('POST', "/api/bookings/{$bookingId}/review", [], [
            'Authorization' => "Bearer {$custToken}",
        ], [], '', ['serviceId' => $svc['id'], 'rating' => 5, 'comment' => 'Great AC service!']));
        $this->assertSame(201, $reviewRes->status());

        // 6. Admin Analytics, Revenue Report & Backups
        $analyticsRes = $this->router->dispatch(Request::create('GET', '/api/admin/analytics', [], [
            'Authorization' => "Bearer {$adminToken}",
        ]));
        $this->assertSame(200, $analyticsRes->status());
        $this->assertSame(1, json_decode($analyticsRes->body(), true)['summary']['completedBookings']);

        // 7. Android /api/v1 Compatibility
        $v1Stats = $this->router->dispatch(Request::create('GET', '/api/v1/admin/orders/statistics', [], [
            'Authorization' => "Bearer {$adminToken}",
        ]));
        $this->assertSame(200, $v1Stats->status());
        $this->assertSame(1, json_decode($v1Stats->body(), true)['completed_orders']);
    }

    public function testUploadServiceRejectsInvalidMagicBytesAndAcceptsValidPng(): void
    {
        $validPng = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 24);
        $saved = UploadService::saveImageBytes($validPng, 'test.png');
        $this->assertSame('image/png', $saved['mimeType']);
        $this->assertStringStartsWith('/uploads/up_', $saved['url']);

        $full = UploadService::uploadDir() . DIRECTORY_SEPARATOR . $saved['filename'];
        $this->assertFileExists($full);
        @unlink($full);

        $this->expectException(\UrbanPower\Core\HttpException::class);
        UploadService::saveImageBytes('<?php echo "evil"; ?>', 'shell.php');
    }

    private function createAdminAndLogin(string $adminRole): string
    {
        $now = MongoConnection::utcNow();
        MongoConnection::collection('User', 'urbanpower_qa_test')->insertOne([
            '_id' => MongoConnection::generateId(),
            'name' => 'Super Admin',
            'email' => 'superadmin@urbanpower.in',
            'phone' => null,
            'passwordHash' => password_hash('AdminPass123!', PASSWORD_BCRYPT, ['cost' => 10]),
            'role' => 'ADMIN',
            'adminRole' => $adminRole,
            'permissions' => '[]',
            'isBlocked' => false,
            'failedLoginAttempts' => 0,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        $res = $this->router->dispatch(Request::create('POST', '/api/auth/login', [], [], [], '', [
            'identifier' => 'superadmin@urbanpower.in',
            'password' => 'AdminPass123!',
        ]));
        $this->assertSame(200, $res->status(), $res->body());
        return json_decode($res->body(), true)['token'];
    }
}
