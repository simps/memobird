<?php

declare(strict_types=1);

// Only used by the local PHP server started by ClientTest.
$path = getenv('MEMOBIRD_FIXTURE');
if (!$path) {
    http_response_code(500);
    exit;
}

file_put_contents($path, json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'url' => $_SERVER['REQUEST_URI'],
    'type' => $_SERVER['CONTENT_TYPE'],
    'accept' => $_SERVER['HTTP_ACCEPT'] ?? null,
    'body' => file_get_contents('php://input'),
    'fields' => $_POST,
], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);

[$status, $body, $delay] = json_decode(file_get_contents($path . '.reply'), true, flags: JSON_THROW_ON_ERROR);
if ($delay) {
    usleep($delay);
}
if ($status === 307) {
    header('Location: /redirect');
}
http_response_code($status);
header('Content-Type: application/json');
echo $body;
