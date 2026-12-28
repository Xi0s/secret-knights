<?php

declare(strict_types=1);

use SecretKnights\Kernel;
use SecretKnights\Config;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
if (is_file(dirname(__DIR__, 2) . '/.env')) {
    (new Dotenv())->usePutenv()->load(dirname(__DIR__, 2) . '/.env');
}
try {
    Config::validate();
} catch (RuntimeException $error) {
    error_log('Configuration error: ' . $error->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"error":"Server configuration is invalid."}';
    exit;
}
$kernel = new Kernel('prod', false);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
