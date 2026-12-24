<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Config\Rbac;
use UrbanPower\Controllers\AddressController;
use UrbanPower\Controllers\AuthController;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Router;
use UrbanPower\Middleware\AuthMiddleware;
use UrbanPower\Middleware\CorsMiddleware;
use UrbanPower\Middleware\CsrfMiddleware;
use UrbanPower\Middleware\RateLimitMiddleware;

Env::load(dirname(__DIR__));

function buildAppRouter(): Router
{
    $router = new Router();
    $router->use(new CorsMiddleware());
    $router->use(new RateLimitMiddleware());

    // Health Check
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

    // Auth & OTP Routes
    $authStrictLimiter = new RateLimitMiddleware(900, 25);
    $authLimiter = new RateLimitMiddleware(900, 80);

    $router->get('/api/auth/csrf-token', [AuthController::class, 'csrfToken']);
    $router->post('/api/auth/register', [AuthController::class, 'register'], [$authLimiter]);
    $router->post('/api/auth/login', [AuthController::class, 'login'], [$authStrictLimiter]);
    $router->post('/api/auth/logout', [AuthController::class, 'logout'], [AuthMiddleware::authenticate()]);
    $router->post('/api/auth/otp/send', [AuthController::class, 'sendOtp'], [$authLimiter]);
    $router->post('/api/auth/otp/verify', [AuthController::class, 'verifyOtp'], [$authLimiter]);
    $router->get('/api/auth/me', [AuthController::class, 'me'], [AuthMiddleware::authenticate()]);
    $router->patch('/api/auth/profile', [AuthController::class, 'updateProfile'], [AuthMiddleware::authenticate()]);

    // Address Routes
    $authOnly = [AuthMiddleware::authenticate()];
    $router->get('/api/addresses', [AddressController::class, 'list'], $authOnly);
    $router->post('/api/addresses', [AddressController::class, 'create'], $authOnly);
    $router->patch('/api/addresses/:id', [AddressController::class, 'update'], $authOnly);
    $router->delete('/api/addresses/:id', [AddressController::class, 'delete'], $authOnly);

    // Admin RBAC & CSRF Foundation Route
    $adminGuard = [
        AuthMiddleware::authenticate(),
        AuthMiddleware::requireRole('ADMIN'),
        CsrfMiddleware::verifyIfCookiePresent(),
    ];
    $router->get('/api/admin/roles', static function (Request $req): Response {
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
    }, $adminGuard);

    return $router;
}

if (PHP_SAPI !== 'cli' || basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'index.php') {
    $router = buildAppRouter();
    $request = Request::fromGlobals();
    $response = $router->dispatch($request);
    $response->send();
}
