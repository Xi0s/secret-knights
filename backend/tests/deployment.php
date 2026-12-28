<?php

declare(strict_types=1);

$root = $argv[1] ?? '';
$public = $argv[2] ?? 'public';
if (is_dir($root)) {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($files as $file) {
        $name = $file->getFilename();
        if (str_starts_with($name, '._') || in_array($name, ['.DS_Store', '__MACOSX'], true)) {
            throw new RuntimeException('Deployment bundle contains macOS metadata: ' . $file->getPathname());
        }
    }
}
if (!is_file($root . "/$public/api/index.php")) {
    throw new RuntimeException('Pass the directory containing the extracted PHP deployment bundle.');
}
foreach (['app/vendor/autoload.php', 'app/backend/schema.sql', "$public/api/.htaccess"] as $file) {
    if (!is_file($root . '/' . $file)) {
        throw new RuntimeException("Deployment bundle is missing $file.");
    }
}
foreach (['app/.env', 'app/backend/tests', 'app/var/cache', "$public/vendor", "$public/app"] as $file) {
    if (file_exists($root . '/' . $file)) {
        throw new RuntimeException("Deployment bundle includes private or local files: $file.");
    }
}
if (!str_contains(file_get_contents($root . "/$public/.htaccess"), 'RewriteRule ^api(?:/.*)?$ api/index.php [END,QSA]')) {
    throw new RuntimeException('The frontend rewrite rules must use the deployed API entry point.');
}

$code = <<<'PHP'
$_SERVER['SCRIPT_NAME'] = $argv[2] . 'api/index.php';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
$_SERVER['SCRIPT_FILENAME'] = $argv[1];
$_SERVER['REQUEST_URI'] = $argv[2] . 'api/' . $argv[3];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PORT'] = '80';
require $argv[1];
echo "\nHTTP_STATUS=", http_response_code();
PHP;

foreach (['/', '/games/knights/'] as $base) {
    foreach (['rooms' => 400, 'not-a-route' => 404] as $route => $expectedStatus) {
        $environment = array_merge(getenv(), [
            'APP_BASE_PATH' => $base,
            'APP_ORIGIN' => 'https://game.example.com',
            'APP_SECRET' => bin2hex(random_bytes(32)),
            'TURN_SECRET' => bin2hex(random_bytes(32)),
            'DATABASE_PASSWORD' => bin2hex(random_bytes(32)),
            'DATABASE_URL' => 'mysql:host=127.0.0.1;dbname=secret_knights',
            'DATABASE_USER' => 'secret_knights',
            'TURN_HOST' => 'turn.example.com',
        ]);
        $process = proc_open(
            [PHP_BINARY, '-r', $code, $root . "/$public/api/index.php", $base, $route],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the deployment request check.');
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || !str_ends_with($output, "HTTP_STATUS=$expectedStatus")) {
            throw new RuntimeException("Unexpected response for {$base}api/$route: $output\n$errors");
        }
        if ($route === 'rooms' && !str_contains($output, '"error":"Invalid request origin."')) {
            throw new RuntimeException('The request did not reach the existing API controller.');
        }
    }
}
echo "PHP deployment bundle and API routing tests passed.\n";
