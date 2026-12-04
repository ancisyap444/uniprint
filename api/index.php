<?php
/**
 * UniPrint REST API — FRONT CONTROLLER.
 *
 * Every request to /api/... arrives here (Apache .htaccess or router.php sends it).
 * Flow:  CORS -> Router (match path) -> Middleware (JWT + role) -> Controller -> JSON response
 *        -> after responding: send queued emails, log the request, run housekeeping.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use UniPrint\Core\ApiException;
use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Response;
use UniPrint\Services\Maintenance;
use UniPrint\Services\Notifier;

$started = microtime(true);

// ---- CORS: lets Postman, Thunder Client and other origins call the API ----
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Paymongo-Signature');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {   // browser "preflight" check
    http_response_code(204);
    exit;
}

$request = Request::fromGlobals();
/** @var \UniPrint\Core\Router $router */
$router = require __DIR__ . '/routes.php';

try {
    if ($request->path === '/api' || $request->path === '/api/') {
        // API index: lists every endpoint (handy for the presentation)
        $response = Response::json([
            'name' => Config::get('app_name') . ' API',
            'version' => '1.0',
            'docs' => '/docs/',
            'endpoints' => array_map(
                fn ($r) => ['method' => $r['method'], 'path' => $r['path'], 'auth' => $r['roles'] ?: 'public'],
                $router->routes()
            ),
        ]);
    } else {
        $response = $router->dispatch($request);
    }
} catch (ApiException $e) {
    Notifier::discard();
    $response = Response::error($e->status, $e->errorCode, $e->getMessage(), $e->fields);
} catch (\PDOException $e) {
    Notifier::discard();
    error_log('[UniPrint DB] ' . $e->getMessage());
    $isConnection = str_contains($e->getMessage(), 'SQLSTATE[HY000] [2002]') || str_contains($e->getMessage(), '[1049]') || str_contains($e->getMessage(), '[1045]');
    $response = $isConnection
        ? Response::error(503, 'database_unavailable', 'Cannot connect to the database. Is MySQL running in XAMPP, and are the details in config/config.php correct?')
        : Response::error(500, 'database_error', Config::get('debug') ? $e->getMessage() : 'A database error occurred.');
} catch (\Throwable $e) {
    Notifier::discard();
    error_log('[UniPrint] ' . $e);
    $response = Response::error(500, 'server_error', Config::get('debug') ? $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')' : 'Something went wrong on our side.');
}

$response->send();

// ---- After the response: things the user should not have to wait for ----
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
try {
    Notifier::flush();
    Database::insert('request_log', [
        'method' => $request->method,
        'path' => mb_substr($request->path, 0, 200),
        'status_code' => $response->status,
        'user_id' => $request->user['sub'] ?? null,
        'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        'ip' => $request->ip(),
    ]);
    Maintenance::maybeRun();
} catch (\Throwable $e) {
    error_log('[UniPrint after-response] ' . $e->getMessage());
}
