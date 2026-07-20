<?php

declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($path === '/redirect') {
    header('Location: /ok', true, 302);
    exit;
}
if ($path === '/ok') {
    http_response_code(200);
    header('Content-Type: application/xml');
    $body = "<?xml version=\"1.0\"?><urlset/>";
    if (str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '')), 'gzip')) {
        $body = gzencode($body);
        header('Content-Encoding: gzip');
    }
    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
}
if ($path === '/truncated') {
    http_response_code(200);
    header('Content-Type: application/xml');
    header('Content-Length: 100');
    echo '<urlset/>';
    exit;
}

http_response_code(503);
header('Content-Type: text/plain');
echo 'temporary failure';
