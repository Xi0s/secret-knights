<?php

declare(strict_types=1);

use SecretKnights\Config;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$original = getenv('APP_BASE_PATH');
$originalTransport = getenv('APP_TRANSPORT');
try {
    foreach (['websocket', 'polling'] as $transport) {
        putenv("APP_TRANSPORT=$transport");
        if (Config::transport() !== $transport) {
            throw new RuntimeException('Configured transport changed.');
        }
    }
    putenv('APP_TRANSPORT=invalid');
    try {
        Config::transport();
        throw new LogicException('Invalid transport accepted.');
    } catch (RuntimeException) {
    }
    putenv('APP_TRANSPORT');
    if (Config::transport() !== 'websocket') {
        throw new RuntimeException('The default transport must preserve WebSockets.');
    }
    foreach (['/' => '/api/session', '/games/knights/' => '/games/knights/api/session'] as $base => $url) {
        putenv("APP_BASE_PATH=$base");
        if (Config::basePath() !== $base) {
            throw new RuntimeException('Configured application base path changed.');
        }
        $request = Request::create($url, 'GET', [], [], [], [
            'SCRIPT_NAME' => $base . 'index.php',
            'PHP_SELF' => $base . 'index.php',
            'SCRIPT_FILENAME' => '/app/backend/public/index.php',
        ]);
        if ($request->getPathInfo() !== '/api/session') {
            throw new RuntimeException('Apache subfolder requests must resolve to the API routes.');
        }
    }
    foreach (['games/knights/', '/games/knights', '//games/', '/games/../', '/games/?x=1', '/games/%2f/'] as $invalid) {
        putenv("APP_BASE_PATH=$invalid");
        try {
            Config::basePath();
        } catch (RuntimeException) {
            continue;
        }
        throw new RuntimeException("Invalid base path accepted: $invalid");
    }
    putenv('APP_BASE_PATH');
    if (Config::basePath() !== '/') {
        throw new RuntimeException('An unset base path must preserve root deployment.');
    }
    echo "Base path configuration tests passed.\n";
} finally {
    putenv($original === false ? 'APP_BASE_PATH' : "APP_BASE_PATH=$original");
    putenv($originalTransport === false ? 'APP_TRANSPORT' : "APP_TRANSPORT=$originalTransport");
}
