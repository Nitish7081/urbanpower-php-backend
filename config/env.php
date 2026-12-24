<?php

declare(strict_types=1);

namespace UrbanPower\Config;

use Dotenv\Dotenv;

/**
 * Centralized environment configuration mirroring backend/src/config/env.js.
 * Never exposes secret values in exceptions or logs.
 */
final class Env
{
    private static bool $loaded = false;

    public static function load(?string $basePath = null): void
    {
        if (self::$loaded) {
            return;
        }

        $root = $basePath ?? dirname(__DIR__);
        if (is_file($root . DIRECTORY_SEPARATOR . '.env')) {
            $dotenv = Dotenv::createImmutable($root);
            $dotenv->safeLoad();
        }

        self::$loaded = true;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        self::load();
        if (array_key_exists($key, $_ENV)) {
            return (string) $_ENV[$key];
        }
        $val = getenv($key);
        if ($val !== false) {
            return (string) $val;
        }
        return $default;
    }

    public static function nodeEnv(): string
    {
        return self::get('NODE_ENV', 'development') ?: 'development';
    }

    public static function isProduction(): bool
    {
        return self::nodeEnv() === 'production';
    }

    public static function corsOrigins(): array
    {
        $raw = trim((string) self::get('CORS_ORIGIN', 'http://localhost:5173'));
        if ($raw === '*') {
            return ['*'];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    public static function databaseUrl(): string
    {
        return (string) self::get('DATABASE_URL', '');
    }

    public static function mongoDbName(): string
    {
        $explicit = trim((string) self::get('MONGO_DB_NAME', ''));
        if ($explicit !== '') {
            return $explicit;
        }

        $uri = self::databaseUrl();
        if ($uri !== '') {
            $path = parse_url($uri, PHP_URL_PATH);
            if (is_string($path) && trim($path, '/') !== '') {
                return trim($path, '/');
            }
        }

        return 'urbanpower';
    }

    public static function jwtSecret(): string
    {
        $secret = trim((string) self::get('JWT_SECRET', ''));
        if (self::isProduction()) {
            $lower = strtolower($secret);
            $isPlaceholder = $secret === ''
                || strlen($secret) < 32
                || str_contains($lower, 'change_me')
                || str_contains($lower, 'change-this')
                || str_contains($lower, 'replace_with')
                || str_contains($lower, 'metroease-local-dev');

            if ($isPlaceholder) {
                throw new \RuntimeException('JWT_SECRET is missing, too short, or uses a placeholder in production.');
            }
        }

        return $secret !== '' ? $secret : 'metroease-local-dev-jwt-secret-key-2026';
    }

    public static function jwtExpiresIn(): string
    {
        return (string) self::get('JWT_EXPIRES_IN', '7d');
    }

    public static function sandboxOtp(): bool
    {
        return strtolower((string) self::get('SANDBOX_OTP', 'true')) !== 'false';
    }

    public static function rateLimitWindowSeconds(): int
    {
        return max(1, (int) self::get('RATE_LIMIT_WINDOW_SECONDS', '900'));
    }

    public static function rateLimitMaxRequests(): int
    {
        return max(1, (int) self::get('RATE_LIMIT_MAX_REQUESTS', '120'));
    }
}
