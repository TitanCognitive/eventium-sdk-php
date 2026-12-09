<?php

/**
 * A scripted gateway for the transport tests.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * Run by PHP's built-in server, so the client reaches it over a real socket
 * through the same curl path it uses in production. A stubbed transport
 * would test the stub, and header construction, the retry rule and the
 * redirect refusal are all decided by what arrives on a socket.
 *
 * The script and the recorded requests live in script.json beside this
 * file, because the built-in server gives each request its own process and
 * there is no shared memory to put them in.
 */

declare(strict_types=1);

$path = __DIR__ . '/script.json';
$state = ['responses' => [], 'requests' => []];
$raw = @file_get_contents($path);
if (is_string($raw) && $raw !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $state = $decoded + $state;
    }
}

$headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
    }
}

$index = count($state['requests']);
$state['requests'][] = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'target' => $_SERVER['REQUEST_URI'] ?? '',
    'headers' => $headers,
    'body' => (string) file_get_contents('php://input'),
];
file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);

$response = $state['responses'][$index] ?? ['status' => 500, 'body' => '{}'];

http_response_code((int) ($response['status'] ?? 500));
header('Content-Type: ' . ($response['contentType'] ?? 'application/json'));
foreach (($response['headers'] ?? []) as $name => $value) {
    header($name . ': ' . $value);
}
echo (string) ($response['body'] ?? '');
