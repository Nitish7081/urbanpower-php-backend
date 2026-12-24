<?php

declare(strict_types=1);

namespace UrbanPower\Core;

/**
 * Immutable-style HTTP request wrapper supporting PHP-FPM, built-in server, and unit tests.
 */
final class Request
{
    public array $params = [];
    public ?array $user = null;
    public ?string $tokenJti = null;
    public array $validated = [];

    private function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $query,
        private readonly array $headers,
        private readonly array $cookies,
        private readonly string $rawBody,
        private readonly array $jsonBody,
        private readonly array $files,
        private readonly string $ip
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';

        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) {
            $rawBody = '';
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] = (string) $value;
            }
        }

        $jsonBody = [];
        $contentType = strtolower($headers['content-type'] ?? '');
        if ($rawBody !== '' && str_contains($contentType, 'application/json')) {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                $jsonBody = $decoded;
            }
        } elseif (!empty($_POST)) {
            $jsonBody = $_POST;
        }

        $forwarded = $headers['x-forwarded-for'] ?? '';
        $ip = $forwarded !== ''
            ? trim(explode(',', $forwarded)[0])
            : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return new self(
            $method,
            $path,
            $_GET,
            $headers,
            $_COOKIE,
            $rawBody,
            $jsonBody,
            $_FILES,
            $ip
        );
    }

    public static function create(
        string $method = 'GET',
        string $path = '/',
        array $query = [],
        array $headers = [],
        array $cookies = [],
        string $rawBody = '',
        ?array $jsonBody = null,
        string $ip = '127.0.0.1'
    ): self {
        $normalizedHeaders = [];
        foreach ($headers as $k => $v) {
            $normalizedHeaders[strtolower((string) $k)] = (string) $v;
        }

        if ($jsonBody === null && $rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            $jsonBody = is_array($decoded) ? $decoded : [];
        }

        return new self(
            strtoupper($method),
            $path,
            $query,
            $normalizedHeaders,
            $cookies,
            $rawBody,
            $jsonBody ?? [],
            [],
            $ip
        );
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->query;
        }
        return $this->query[$key] ?? $default;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function headers(): array
    {
        return $this->headers;
    }

    public function cookie(string $name, ?string $default = null): ?string
    {
        return $this->cookies[$name] ?? $default;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    public function body(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->jsonBody;
        }
        return $this->jsonBody[$key] ?? $default;
    }

    public function files(): array
    {
        return $this->files;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    public function param(string $key, ?string $default = null): ?string
    {
        return $this->params[$key] ?? $default;
    }
}
