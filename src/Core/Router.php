<?php

declare(strict_types=1);

namespace UrbanPower\Core;

use Throwable;
use UrbanPower\Config\Env;

/**
 * Central REST API router with middleware pipeline and error handling.
 */
final class Router
{
    /** @var array<int, callable> */
    private array $globalMiddleware = [];

    /** @var array<int, array{method: string, pattern: string, regex: string, keys: array<int, string>, handler: callable, middleware: array<int, callable>}> */
    private array $routes = [];

    public function use(callable $middleware): void
    {
        $this->globalMiddleware[] = $middleware;
    }

    public function get(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('GET', $pattern, $handler, $middleware);
    }

    public function post(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('POST', $pattern, $handler, $middleware);
    }

    public function put(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('PUT', $pattern, $handler, $middleware);
    }

    public function patch(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('PATCH', $pattern, $handler, $middleware);
    }

    public function delete(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('DELETE', $pattern, $handler, $middleware);
    }

    public function add(string $method, string $pattern, callable $handler, array $middleware = []): void
    {
        $keys = [];
        $regex = preg_replace_callback(
            '/:([a-zA-Z_][a-zA-Z0-9_]*)/',
            static function (array $matches) use (&$keys): string {
                $keys[] = $matches[1];
                return '([^/]+)';
            },
            $pattern
        );

        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => '#^' . $regex . '$#',
            'keys' => $keys,
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    public function dispatch(Request $request): Response
    {
        try {
            $routeMatch = $this->matchRoute($request->method(), $request->path());

            $terminal = static function (Request $req) use ($routeMatch): Response {
                if ($req->method() === 'OPTIONS') {
                    return Response::text('', 204);
                }

                if ($routeMatch === null) {
                    return Response::error(
                        "Route not found: {$req->method()} {$req->path()}",
                        404
                    );
                }

                $req->params = $routeMatch['params'];
                $handler = $routeMatch['route']['handler'];
                $result = $handler($req);

                return $result instanceof Response ? $result : Response::json($result);
            };

            $pipeline = $terminal;
            $stack = $this->globalMiddleware;
            if ($routeMatch !== null) {
                $stack = array_merge($stack, $routeMatch['route']['middleware']);
            }

            foreach (array_reverse($stack) as $mw) {
                $next = $pipeline;
                $pipeline = static function (Request $req) use ($mw, $next): Response {
                    $res = $mw($req, $next);
                    return $res instanceof Response ? $res : Response::json($res);
                };
            }

            return $pipeline($request);
        } catch (ValidationException $e) {
            return Response::error($e->getMessage(), 400, $e->issues());
        } catch (HttpException $e) {
            return Response::error($e->getMessage(), $e->statusCode());
        } catch (Throwable $e) {
            $status = 500;
            $message = Env::isProduction() ? 'Internal server error' : ($e->getMessage() ?: 'Internal server error');
            if (!Env::isProduction()) {
                error_log('[API Error] ' . $e->getMessage());
            } else {
                error_log('[API Error] Internal server error');
            }
            return Response::error($message, $status);
        }
    }

    private function matchRoute(string $method, string $path): ?array
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (preg_match($route['regex'], $path, $matches) === 1) {
                array_shift($matches);
                $params = [];
                foreach ($route['keys'] as $i => $key) {
                    $params[$key] = urldecode($matches[$i] ?? '');
                }
                return ['route' => $route, 'params' => $params];
            }
        }
        return null;
    }
}

final class HttpException extends \RuntimeException
{
    public function __construct(string $message, private readonly int $statusCode = 400)
    {
        parent::__construct($message, $statusCode);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
