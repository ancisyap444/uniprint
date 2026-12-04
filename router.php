<?php
/**
 * Router for PHP's built-in development server (does the same job as .htaccess):
 *
 *     C:\xampp\php\php.exe -S localhost:8000 router.php
 *
 * - /api/...           -> api/index.php (the REST API)
 * - private folders    -> 403
 * - everything else    -> static files (HTML, CSS, JS, images)
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (preg_match('#^/api(/|$)#', $path)) {
    require __DIR__ . '/api/index.php';
    return true;
}

if (preg_match('#^/(src|config|storage|database|tests)(/|$)#', $path) || preg_match('#/\.#', $path)) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}

$file = __DIR__ . $path;
if (is_dir($file)) {
    $file = rtrim($file, '/\\') . '/index.html';
    if (is_file($file)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($file);
        return true;
    }
}
if (is_file($file)) {
    return false; // let the built-in server send the static file
}

http_response_code(404);
$notFound = __DIR__ . '/404.html';
if (is_file($notFound)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($notFound);
} else {
    echo 'Not found';
}
return true;
