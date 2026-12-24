<?php

declare(strict_types=1);

namespace UrbanPower\Middleware;

use UrbanPower\Config\Env;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;

/**
 * Double-submit CSRF cookie middleware matching backend/src/middleware/csrf.js.
 */
final class CsrfMiddleware
{
    public static function issueCsrfToken(Response $response): array
    {
        $token = bin2hex(random_bytes(24));
        $response->withCookie(
            'up_csrf',
            $token,
            86400,
            '/',
            false,
            Env::isProduction(),
            'Lax'
        );
        return ['token' => $token, 'response' => $response];
    }

    public static function verifyIfCookiePresent(): callable
    {
        return static function (Request $request, callable $next): Response {
            if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                return $next($request);
            }

            $cookieToken = $request->cookie('up_csrf');
            if ($cookieToken === null || $cookieToken === '') {
                // Non-cookie clients (mobile app, PHPUnit, curl with Bearer) proceed with JWT auth
                return $next($request);
            }

            $headerToken = $request->header('x-csrf-token', '');
            if ($headerToken === null || $headerToken === '' || !hash_equals($cookieToken, $headerToken)) {
                return Response::error('Invalid or missing CSRF token. Refresh session and try again.', 403);
            }

            return $next($request);
        };
    }
}
