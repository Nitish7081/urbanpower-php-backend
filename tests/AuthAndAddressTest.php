<?php

declare(strict_types=1);

namespace UrbanPower\Tests;

use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\TestCase;
use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Router;
use UrbanPower\Middleware\AuthMiddleware;
use UrbanPower\Middleware\CsrfMiddleware;
use UrbanPower\Services\SmsService;

require_once dirname(__DIR__) . '/public/index.php';

/**
 * Milestone 2 integration tests targeting isolated `urbanpower_qa_test` MongoDB database.
 */
final class AuthAndAddressTest extends TestCase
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
        MongoConnection::reset();

        $ping = MongoConnection::ping('urbanpower_qa_test');
        if (!$ping['connected']) {
            $this->markTestSkipped('MongoDB QA instance unreachable.');
        }

        foreach (['User', 'OtpCode', 'OtpRateLimit', 'Address', 'AdminSession', 'AuditLog'] as $col) {
            MongoConnection::collection($col, 'urbanpower_qa_test')->deleteMany([]);
        }

        $this->router = \buildAppRouter();
    }

    public function testRegisterLoginWrongPasswordAndFiveAttemptLockout(): void
    {
        $regRes = $this->router->dispatch(Request::create('POST', '/api/auth/register', [], [], [], '', [
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'phone' => '9876543210',
            'password' => 'secret123',
        ]));
        $this->assertSame(201, $regRes->status());
        $regData = json_decode($regRes->body(), true);
        $this->assertArrayHasKey('token', $regData);
        $this->assertArrayNotHasKey('passwordHash', $regData['user']);

        for ($i = 0; $i < 4; $i++) {
            $fail = $this->router->dispatch(Request::create('POST', '/api/auth/login', [], [], [], '', [
                'identifier' => 'customer@example.com',
                'password' => 'wrongpass',
            ]));
            $this->assertSame(401, $fail->status());
        }

        // 5th failed attempt triggers lockout
        $fifth = $this->router->dispatch(Request::create('POST', '/api/auth/login', [], [], [], '', [
            'identifier' => 'customer@example.com',
            'password' => 'wrongpass',
        ]));
        $this->assertSame(401, $fifth->status());

        // 6th attempt even with correct password returns 429 locked
        $locked = $this->router->dispatch(Request::create('POST', '/api/auth/login', [], [], [], '', [
            'identifier' => 'customer@example.com',
            'password' => 'secret123',
        ]));
        $this->assertSame(429, $locked->status());
    }

    public function testOtpSendVerifyAndExpiredOtp(): void
    {
        SmsService::resetPhoneOtpRateLimit('9811112222');

        $send = $this->router->dispatch(Request::create('POST', '/api/auth/otp/send', [], [], [], '', [
            'phone' => '9811112222',
            'purpose' => 'LOGIN',
        ]));
        $this->assertSame(200, $send->status());
        $sendData = json_decode($send->body(), true);
        $this->assertArrayHasKey('devOtp', $sendData);

        $verify = $this->router->dispatch(Request::create('POST', '/api/auth/otp/verify', [], [], [], '', [
            'phone' => '9811112222',
            'code' => $sendData['devOtp'],
            'name' => 'OTP User',
        ]));
        $this->assertSame(200, $verify->status(), $verify->body());
        $verifyData = json_decode($verify->body(), true);
        $this->assertTrue($verifyData['user']['isPhoneVerified']);

        // Single-use: reusing the same OTP fails
        $reuse = $this->router->dispatch(Request::create('POST', '/api/auth/otp/verify', [], [], [], '', [
            'phone' => '9811112222',
            'code' => $sendData['devOtp'],
        ]));
        $this->assertSame(400, $reuse->status());

        // Expired OTP check
        MongoConnection::collection('OtpCode', 'urbanpower_qa_test')->insertOne([
            '_id' => MongoConnection::generateId(),
            'phone' => '9811112222',
            'code' => '654321',
            'purpose' => 'LOGIN',
            'expiresAt' => new UTCDateTime((time() - 60) * 1000),
            'consumed' => false,
            'createdAt' => MongoConnection::utcNow(),
        ]);
        $expired = $this->router->dispatch(Request::create('POST', '/api/auth/otp/verify', [], [], [], '', [
            'phone' => '9811112222',
            'code' => '654321',
        ]));
        $this->assertSame(400, $expired->status());
    }

    public function testAdminSessionRevocationAndCsrfProtection(): void
    {
        $adminId = MongoConnection::generateId();
        MongoConnection::collection('User', 'urbanpower_qa_test')->insertOne([
            '_id' => $adminId,
            'name' => 'QA Admin',
            'email' => 'admin@urbanpower.in',
            'phone' => null,
            'passwordHash' => password_hash('AdminPass123!', PASSWORD_BCRYPT, ['cost' => 10]),
            'role' => 'ADMIN',
            'adminRole' => 'FINANCE_MANAGER',
            'permissions' => '[]',
            'isBlocked' => false,
            'failedLoginAttempts' => 0,
            'createdAt' => MongoConnection::utcNow(),
            'updatedAt' => MongoConnection::utcNow(),
        ]);

        $loginRes = $this->router->dispatch(Request::create('POST', '/api/auth/login', [], [], [], '', [
            'identifier' => 'admin@urbanpower.in',
            'password' => 'AdminPass123!',
        ]));
        $this->assertSame(200, $loginRes->status());
        $token = json_decode($loginRes->body(), true)['token'];

        $rolesRes = $this->router->dispatch(Request::create('GET', '/api/admin/roles', [], [
            'Authorization' => "Bearer {$token}",
        ]));
        $this->assertSame(200, $rolesRes->status());

        // Logout revokes AdminSession
        $logoutRes = $this->router->dispatch(Request::create('POST', '/api/auth/logout', [], [
            'Authorization' => "Bearer {$token}",
        ]));
        $this->assertSame(200, $logoutRes->status());

        // Reusing revoked admin token fails with 401
        $afterRevoke = $this->router->dispatch(Request::create('GET', '/api/admin/roles', [], [
            'Authorization' => "Bearer {$token}",
        ]));
        $this->assertSame(401, $afterRevoke->status());

        // CSRF double-submit check
        $csrfRouter = new Router();
        $csrfRouter->post('/api/admin/test-csrf', static fn (): Response => Response::json(['ok' => true]), [
            CsrfMiddleware::verifyIfCookiePresent(),
        ]);
        $badCsrf = $csrfRouter->dispatch(Request::create('POST', '/api/admin/test-csrf', [], ['X-CSRF-Token' => 'wrong'], ['up_csrf' => 'expected']));
        $this->assertSame(403, $badCsrf->status());

        $goodCsrf = $csrfRouter->dispatch(Request::create('POST', '/api/admin/test-csrf', [], ['X-CSRF-Token' => 'expected'], ['up_csrf' => 'expected']));
        $this->assertSame(200, $goodCsrf->status());
    }

    public function testAddressCrudAndOwnership(): void
    {
        $u1 = json_decode($this->router->dispatch(Request::create('POST', '/api/auth/register', [], [], [], '', [
            'name' => 'User One',
            'email' => 'u1@example.com',
            'password' => 'pass1234',
        ]))->body(), true);

        $u2 = json_decode($this->router->dispatch(Request::create('POST', '/api/auth/register', [], [], [], '', [
            'name' => 'User Two',
            'email' => 'u2@example.com',
            'password' => 'pass1234',
        ]))->body(), true);

        $createRes = $this->router->dispatch(Request::create('POST', '/api/addresses', [], [
            'Authorization' => 'Bearer ' . $u1['token'],
        ], [], '', [
            'fullAddress' => '123 Sector 18, Noida',
            'city' => 'Noida',
            'pincode' => '201301',
        ]));
        $this->assertSame(201, $createRes->status());
        $addrId = json_decode($createRes->body(), true)['address']['id'];

        // User 2 cannot update or delete User 1's address
        $hijackPatch = $this->router->dispatch(Request::create('PATCH', "/api/addresses/{$addrId}", [], [
            'Authorization' => 'Bearer ' . $u2['token'],
        ], [], '', ['city' => 'Delhi']));
        $this->assertSame(404, $hijackPatch->status());

        $hijackDel = $this->router->dispatch(Request::create('DELETE', "/api/addresses/{$addrId}", [], [
            'Authorization' => 'Bearer ' . $u2['token'],
        ]));
        $this->assertSame(404, $hijackDel->status());

        // User 1 can delete
        $del = $this->router->dispatch(Request::create('DELETE', "/api/addresses/{$addrId}", [], [
            'Authorization' => 'Bearer ' . $u1['token'],
        ]));
        $this->assertSame(200, $del->status());
    }
}
