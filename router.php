<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (str_starts_with($path, '/backend/storage/') || $path === '/backend/schema.sql') {
    http_response_code(404);
    exit;
}
if (str_starts_with($path, '/api/')) {
    require __DIR__ . '/backend/api.php';
    exit;
}

$file = __DIR__ . $path;
if ($path !== '/' && is_file($file)) {
    return false;
}
if ($path === '/' || $path === '/index.html') {
    readfile(__DIR__ . '/index.html');
    exit;
}
http_response_code(404);
if (is_file(__DIR__ . '/404.html')) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/404.html');
    exit;
}
header('Content-Type: text/plain; charset=utf-8');
echo 'Not found';
