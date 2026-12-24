<?php

declare(strict_types=1);

namespace UrbanPower\Tests;

use PHPUnit\Framework\TestCase;
use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Config\Rbac;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Router;
use UrbanPower\Core\Validator;
use UrbanPower\Middleware\CorsMiddleware;
use UrbanPower\Middleware\RateLimitMiddleware;

final class FoundationTest extends TestCase
{
    public function testRouterDispatchesRouteWithParamsAndSecurityHeaders(): void
    {
        $router = new Router();
        $router->use(new CorsMiddleware());
        $router->get('/api/items/:id', static function (Request $req): Response {
            return Response::json(['id' => $req->param('id')]);
        });

        $req = Request::create('GET', '/api/items/abc_123', [], ['Origin' => 'http://localhost:5173']);
        $res = $router->dispatch($req);

        $this->assertSame(200, $res->status());
        $this->assertSame('{"id":"abc_123"}', $res->body());
        $headers = $res->headers();
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        $this->assertSame('http://localhost:5173', $headers['Access-Control-Allow-Origin']);
    }

    public function testRouterHandles404AndHttpExceptionCleanly(): void
    {
        $router = new Router();
        $router->get('/api/fail', static function (): Response {
            throw new HttpException('Forbidden resource', 403);
        });

        $notFound = $router->dispatch(Request::create('GET', '/api/unknown'));
        $this->assertSame(404, $notFound->status());
        $this->assertStringContainsString('Route not found', $notFound->body());

        $forbidden = $router->dispatch(Request::create('GET', '/api/fail'));
        $this->assertSame(403, $forbidden->status());
        $this->assertSame('{"error":"Forbidden resource"}', $forbidden->body());
    }

    public function testValidatorReturnsZodCompatibleIssuesOnFailure(): void
    {
        $router = new Router();
        $router->post('/api/validate-test', static function (Request $req): Response {
            $data = Validator::validate($req->body(), [
                'phone' => 'required|phone_in',
                'email' => 'required|email',
            ]);
            return Response::json($data);
        });

        $res = $router->dispatch(Request::create('POST', '/api/validate-test', [], [], [], '', [
            'phone' => '12345',
            'email' => 'not-an-email',
        ]));

        $this->assertSame(400, $res->status());
        $payload = json_decode($res->body(), true);
        $this->assertArrayHasKey('error', $payload);
        $this->assertCount(2, $payload['issues']);
    }

    public function testRateLimitMiddlewareBlocksExcessiveRequests(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'up_test_rl_' . bin2hex(random_bytes(4));
        $router = new Router();
        $router->use(new RateLimitMiddleware(60, 2, $dir));
        $router->get('/api/ping', static fn (): Response => Response::json(['ok' => true]));

        $r1 = $router->dispatch(Request::create('GET', '/api/ping'));
        $r2 = $router->dispatch(Request::create('GET', '/api/ping'));
        $r3 = $router->dispatch(Request::create('GET', '/api/ping'));

        $this->assertSame(200, $r1->status());
        $this->assertSame(200, $r2->status());
        $this->assertSame(429, $r3->status());
        $this->assertSame('0', $r3->headers()['RateLimit-Remaining']);
    }

    public function testMongoDocumentNormalizationPreservesStringIdAndUtcDateTime(): void
    {
        $dt = MongoConnection::toUtcDateTime('2026-12-24T06:30:00.000Z');
        $normalized = MongoConnection::normalizeDocument([
            '_id' => 'ckxyz1234567890',
            'createdAt' => $dt,
            'nested' => ['updatedAt' => $dt],
        ]);

        $this->assertSame('ckxyz1234567890', $normalized['id']);
        $this->assertArrayNotHasKey('_id', $normalized);
        $this->assertSame('2026-12-24T06:30:00.000Z', $normalized['createdAt']);
        $this->assertSame('2026-12-24T06:30:00.000Z', $normalized['nested']['updatedAt']);
    }

    public function testRbacResolvesRolesAndPermissions(): void
    {
        $admin = ['role' => 'ADMIN', 'adminRole' => 'FINANCE_MANAGER', 'permissions' => '["custom:read"]'];
        $this->assertSame('FINANCE_MANAGER', Rbac::getEffectiveAdminRole($admin));
        $this->assertTrue(Rbac::hasPermission($admin, 'payments:write'));
        $this->assertTrue(Rbac::hasPermission($admin, 'custom:read'));
        $this->assertFalse(Rbac::hasPermission($admin, 'scrap:write'));
    }

    public function testMongoPingOnQaDatabase(): void
    {
        Env::load(dirname(__DIR__));
        if (Env::databaseUrl() === '') {
            $this->markTestSkipped('DATABASE_URL not set for live MongoDB ping test.');
        }

        $ping = MongoConnection::ping('urbanpower_qa_test');
        $this->assertTrue($ping['connected'], 'Expected MongoDB ping to succeed on QA database.');
    }

    public function testProductionModeRejectsWeakOrPlaceholderJwtSecret(): void
    {
        $prevEnv = $_ENV['NODE_ENV'] ?? null;
        $prevJwt = $_ENV['JWT_SECRET'] ?? null;

        try {
            $_ENV['NODE_ENV'] = 'production';
            foreach (['', 'short', 'CHANGE_ME_TO_A_LONG_RANDOM_SECRET', 'metroease-local-dev-jwt-secret-key-2026'] as $bad) {
                $_ENV['JWT_SECRET'] = $bad;
                $threw = false;
                try {
                    Env::jwtSecret();
                } catch (\RuntimeException) {
                    $threw = true;
                }
                $this->assertTrue($threw, "Expected production mode to reject insecure JWT_SECRET: {$bad}");
            }

            $_ENV['JWT_SECRET'] = str_repeat('a1b2c3d4', 8);
            $this->assertSame(64, strlen(Env::jwtSecret()));
        } finally {
            if ($prevEnv === null) {
                unset($_ENV['NODE_ENV']);
            } else {
                $_ENV['NODE_ENV'] = $prevEnv;
            }
            if ($prevJwt === null) {
                unset($_ENV['JWT_SECRET']);
            } else {
                $_ENV['JWT_SECRET'] = $prevJwt;
            }
        }
    }
}
