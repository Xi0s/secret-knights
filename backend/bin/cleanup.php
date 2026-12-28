<?php

declare(strict_types=1);

use SecretKnights\Store;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
if (is_file(dirname(__DIR__, 2) . '/.env')) {
    (new Dotenv())->usePutenv()->load(dirname(__DIR__, 2) . '/.env');
}
$store = new Store();
$store->db->exec('DELETE FROM rooms WHERE updated_at <= NOW() - INTERVAL 24 HOUR');
$store->db->exec('DELETE FROM rate_limits WHERE expires_at <= NOW()');
$store->db->exec('DELETE FROM transfers WHERE expires_at <= NOW()');
