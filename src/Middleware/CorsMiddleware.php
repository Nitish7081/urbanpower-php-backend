<?php

declare(strict_types=1);

namespace UrbanPower\Middleware;

use UrbanPower\Config\Env;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;

/**
 * CORS middleware mirroring Express cors({ origin, credentials: true }).
 */
final class CorsMiddleware
{
    public function __invoke(Request $request, callable $next): Response
    {
        $origin = $request->header('origin');
        $allowed = Env::corsOrigins();
        $allowOrigin = null;

        if ($origin !== null && $origin !== '') {
            if (in_array('*', $allowed, true) || in_array($origin, $allowed, true)) {
                $allowOrigin = $origin;
            }
        }

        if ($request->method() === 'OPTIONS') {
            $response = Response::text('', 204);
        } else {
            $response = $next($request);
        }

        if ($allowOrigin !== null) {
            $response->withHeader('Access-Control-Allow-Origin', $allowOrigin);
            $response->withHeader('Vary', 'Origin');
            $response->withHeader('Access-Control-Allow-Credentials', 'true');
            $response->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
            $response->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-CSRF-Token');
        }

        return $response;
    }
}
