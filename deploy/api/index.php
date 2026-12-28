<?php

declare(strict_types=1);

// Keep /api in Symfony's route path when the front controller lives inside it.
$base = dirname(dirname($_SERVER['SCRIPT_NAME']));
$base = $base === '/' ? '' : $base;
$_SERVER['SCRIPT_NAME'] = $base . '/index.php';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];

$appDirectory = dirname(__DIR__, 2) . '/app';
require $appDirectory . '/backend/public/index.php';
