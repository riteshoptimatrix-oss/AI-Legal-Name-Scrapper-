<?php
declare(strict_types=1);

/**
 * Built-in PHP development server router:
 *   php -S 127.0.0.1:8001 -t php74 php74/router.php
 */

$uriPath = isset($_SERVER['REQUEST_URI']) ? parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) : '/';
if (!is_string($uriPath)) {
    $uriPath = '/';
}

if ($uriPath === '/health') {
    $_GET['action'] = 'health';
    require __DIR__ . '/api.php';
    return true;
}

if ($uriPath === '/api/lookup' || $uriPath === '/api.php') {
    require __DIR__ . '/api.php';
    return true;
}

if ($uriPath === '/' || $uriPath === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/index.html');
    return true;
}

$requestedFile = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uriPath);
if (is_file($requestedFile)) {
    return false;
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(array('detail' => 'Not found.'));
return true;
