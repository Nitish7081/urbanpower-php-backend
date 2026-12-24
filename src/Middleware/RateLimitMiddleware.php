<?php

declare(strict_types=1);

namespace UrbanPower\Middleware;

use UrbanPower\Config\Env;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;

/**
 * File-backed sliding-window rate limiter safe across PHP-FPM workers.
 */
final class RateLimitMiddleware
{
    private string $storageDir;
    private int $windowSeconds;
    private int $maxRequests;
    private bool $isCustomStorage;

    public function __construct(?int $windowSeconds = null, ?int $maxRequests = null, ?string $storageDir = null)
    {
        $this->windowSeconds = $windowSeconds ?? Env::rateLimitWindowSeconds();
        $this->maxRequests = $maxRequests ?? Env::rateLimitMaxRequests();
        $this->isCustomStorage = $storageDir !== null;
        $this->storageDir = $storageDir ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'urbanpower_ratelimit');

        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0770, true);
        }
    }

    public function __invoke(Request $request, callable $next): Response
    {
        if ($request->method() === 'OPTIONS') {
            return $next($request);
        }
        if (!$this->isCustomStorage && Env::nodeEnv() === 'test') {
            return $next($request);
        }

        $key = hash('sha256', $request->ip() . '|' . $this->bucketForPath($request->path()));
        $file = $this->storageDir . DIRECTORY_SEPARATOR . $key . '.json';
        $now = time();

        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            return $next($request);
        }

        $remaining = $this->maxRequests;
        $resetAt = $now + $this->windowSeconds;
        $blocked = false;

        try {
            if (flock($fp, LOCK_EX)) {
                $raw = stream_get_contents($fp);
                $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

                if (!is_array($data) || ($data['resetAt'] ?? 0) <= $now) {
                    $data = ['count' => 0, 'resetAt' => $now + $this->windowSeconds];
                }

                $data['count'] = (int) $data['count'] + 1;
                $resetAt = (int) $data['resetAt'];

                if ($data['count'] > $this->maxRequests) {
                    $blocked = true;
                    $remaining = 0;
                } else {
                    $remaining = max(0, $this->maxRequests - $data['count']);
                }

                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, json_encode($data));
                fflush($fp);
                flock($fp, LOCK_UN);
            }
        } finally {
            fclose($fp);
        }

        if ($blocked) {
            return Response::error('Too many requests, please try again shortly.', 429)
                ->withHeader('RateLimit-Limit', (string) $this->maxRequests)
                ->withHeader('RateLimit-Remaining', '0')
                ->withHeader('RateLimit-Reset', (string) max(1, $resetAt - $now));
        }

        $response = $next($request);
        return $response
            ->withHeader('RateLimit-Limit', (string) $this->maxRequests)
            ->withHeader('RateLimit-Remaining', (string) $remaining)
            ->withHeader('RateLimit-Reset', (string) max(1, $resetAt - $now));
    }

    private function bucketForPath(string $path): string
    {
        if (str_starts_with($path, '/api/auth/') || str_starts_with($path, '/api/v1/auth/')) {
            return 'auth';
        }
        return 'api';
    }
}
