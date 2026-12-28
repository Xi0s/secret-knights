<?php

declare(strict_types=1);

use SecretKnights\Socket;
use SecretKnights\Store;
use Symfony\Component\Dotenv\Dotenv;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
if (is_file(dirname(__DIR__, 2) . '/.env')) {
    (new Dotenv())->usePutenv()->load(dirname(__DIR__, 2) . '/.env');
}
TcpConnection::$defaultMaxPackageSize = 32768;
Worker::$pidFile = '/tmp/secret-knights-socket.pid';
Worker::$logFile = '/tmp/secret-knights-socket.log';
$worker = new Worker('websocket://0.0.0.0:8081');
$worker->count = 1;
$worker->onWorkerStart = static function (Worker $worker): void {
    $store = new Store();
    $socket = new Socket($store);
    $worker->onWebSocketConnect = [$socket, 'onOpen'];
    $worker->onMessage = [$socket, 'onMessage'];
    $worker->onClose = [$socket, 'onClose'];
    $worker->onError = [$socket, 'onError'];
    Timer::add(3600, static function () use ($store): void {
        try {
            $store->db->exec('DELETE FROM rooms WHERE updated_at <= NOW() - INTERVAL 24 HOUR');
            $store->db->exec('DELETE FROM rate_limits WHERE expires_at <= NOW()');
            $store->db->exec('DELETE FROM transfers WHERE expires_at <= NOW()');
        } catch (Throwable $e) {
            error_log('Cleanup failed: ' . $e->getMessage());
        }
    });
};
Worker::runAll();
