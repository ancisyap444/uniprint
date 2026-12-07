<?php
declare(strict_types=1);

namespace UniPrint\Core;

use UniPrint\Middleware\AuthMiddleware;
use UniPrint\Middleware\IdempotencyMiddleware;
use UniPrint\Services\Audit;

/** Maps "METHOD /path/{param}" to a controller method; the third argument lists the allowed roles. */
final class Router
{
    private array $routes = [];

    public function get(string $path, array $handler, array $roles = []): void
    {
        $this->add('GET', $path, $handler, $roles);
    }

    public function post(string $path, array $handler, array $roles = []): void
    {
        $this->add('POST', $path, $handler, $roles);
    }

    public function put(string $path, array $handler, array $roles = []): void
    {
        $this->add('PUT', $path, $handler, $roles);
    }

    public function patch(string $path, array $handler, array $roles = []): void
    {
        $this->add('PATCH', $path, $handler, $roles);
    }

    public function delete(string $path, array $handler, array $roles = []): void
    {
        $this->add('DELETE', $path, $handler, $roles);
    }

    private function add(string $method, string $path, array $handler, array $roles): void
    {
        // Turn /api/jobs/{ref} into the regex #^/api/jobs/(?P<ref>[^/]+)$#
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $path) . '$#';
        $this->routes[] = compact('method', 'path', 'regex', 'handler', 'roles');
    }

    /** Returns all routes (used by the API index endpoint). */
    public function routes(): array
    {
        return $this->routes;
    }

    public function dispatch(Request $request): Response
    {
        $pathMatched = false;

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }

            $request->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);

            // Middleware 1: authentication + role authorization
            if ($route['roles']) {
                AuthMiddleware::handle($request, $route['roles']);
            }
            Audit::setContext($request);

            // Middleware 2: Idempotency-Key (replay a saved response instead of running twice)
            $replay = IdempotencyMiddleware::before($request);
            if ($replay !== null) {
                return $replay;
            }

            [$class, $method] = $route['handler'];
            try {
                $result = (new $class())->$method($request);
            } catch (\Throwable $e) {
                IdempotencyMiddleware::release($request);
                throw $e;
            }
            $response = $result instanceof Response ? $result : Response::json($result);
            IdempotencyMiddleware::after($request, $response);
            return $response;
        }

        if ($pathMatched) {
            throw new ApiException(405, 'method_not_allowed', "Method {$request->method} is not allowed on {$request->path}.");
        }
        throw ApiException::notFound("No endpoint matches {$request->method} {$request->path}.");
    }
}
