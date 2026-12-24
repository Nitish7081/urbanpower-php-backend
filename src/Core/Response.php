<?php

declare(strict_types=1);

namespace UrbanPower\Core;

/**
 * HTTP response builder with security headers and JSON/text/XML output.
 */
final class Response
{
    private int $status = 200;
    private array $headers = [];
    /** @var array<int, string> */
    private array $cookies = [];
    private string $body = '';

    public function __construct()
    {
        $this->withSecurityHeaders();
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        $res = new self();
        $res->status = $status;
        $res->headers['Content-Type'] = 'application/json; charset=utf-8';
        foreach ($headers as $k => $v) {
            $res->headers[$k] = $v;
        }
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $res->body = $encoded === false ? '{"error":"JSON serialization failed"}' : $encoded;
        return $res;
    }

    public static function error(string $message, int $status = 500, ?array $issues = null): self
    {
        $payload = ['error' => $message];
        if ($issues !== null) {
            $payload['issues'] = $issues;
        }
        return self::json($payload, $status);
    }

    public static function text(string $content, int $status = 200, string $contentType = 'text/plain; charset=utf-8'): self
    {
        $res = new self();
        $res->status = $status;
        $res->headers['Content-Type'] = $contentType;
        $res->body = $content;
        return $res;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function withStatus(int $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function withCookie(
        string $name,
        string $value,
        int $maxAge = 86400,
        string $path = '/',
        bool $httpOnly = false,
        bool $secure = false,
        string $sameSite = 'Lax'
    ): self {
        $parts = [
            rawurlencode($name) . '=' . rawurlencode($value),
            'Max-Age=' . $maxAge,
            'Path=' . $path,
            'SameSite=' . $sameSite,
        ];
        if ($secure) {
            $parts[] = 'Secure';
        }
        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }
        $this->cookies[] = implode('; ', $parts);
        return $this;
    }

    public function cookies(): array
    {
        return $this->cookies;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function headers(): array
    {
        return $this->headers;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}");
            }
            foreach ($this->cookies as $cookieHeader) {
                header("Set-Cookie: {$cookieHeader}", false);
            }
        }
        echo $this->body;
    }

    private function withSecurityHeaders(): void
    {
        $this->headers['X-Content-Type-Options'] = 'nosniff';
        $this->headers['X-Frame-Options'] = 'SAMEORIGIN';
        $this->headers['Referrer-Policy'] = 'strict-origin-when-cross-origin';
        $this->headers['X-XSS-Protection'] = '0';
        $this->headers['Cross-Origin-Resource-Policy'] = 'cross-origin';
        $this->headers['Permissions-Policy'] = 'camera=(), microphone=(), geolocation=()';
    }
}
