<?php

declare(strict_types=1);

use SecretKnights\Game;
use SecretKnights\Store;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$store = new Store();
$room = bin2hex(random_bytes(16));
$store->db->beginTransaction();
try {
    $stmt = $store->db->prepare('INSERT INTO rooms (id, state, updated_at) VALUES (?, ?, NOW())');
    $stmt->execute([$room, json_encode(Game::lobby('p0', 'Host'), JSON_THROW_ON_ERROR)]);
    $insert = $store->db->prepare('INSERT INTO chat_messages (room_id, name, message) VALUES (?, ?, ?)');
    for ($i = 1; $i <= 111; ++$i) {
        $insert->execute([$room, 'Host', "message $i"]);
    }
    $recent = $store->chat($room);
    if (!$recent['hasMore'] || count($recent['messages']) !== 100 || $recent['messages'][0]['text'] !== 'message 12') {
        throw new RuntimeException('Recent chat page is not ordered or bounded correctly.');
    }
    $older = $store->chat($room, $recent['messages'][0]['id']);
    if ($older['hasMore'] || count($older['messages']) !== 11 || $older['messages'][0]['text'] !== 'message 1') {
        throw new RuntimeException('Earlier chat page is incomplete or ordered incorrectly.');
    }
    foreach (["' OR 1=1 -- ", "'; DROP TABLE rooms; --", '0 OR 1=1'] as $payload) {
        if ($store->game($payload) !== null || $store->session($payload) !== null || $store->chat($payload)['messages'] !== []) {
            throw new RuntimeException('SQL injection payload escaped its query parameter.');
        }
        try {
            $store->lockedGame($payload);
            throw new RuntimeException('SQL injection payload selected a room.');
        } catch (DomainException) {
        }
    }
    $payload = "Robert'); DROP TABLE chat_messages; --";
    $insert->execute([$room, $payload, $payload]);
    $messages = $store->chat($room)['messages'];
    $message = end($messages);
    if ($message['name'] !== $payload || $message['text'] !== $payload) {
        throw new RuntimeException('SQL-like names and messages must be stored as literal text.');
    }
    $token = $store->createSession($room, 'p0');
    if (($store->session($token)['room_id'] ?? null) !== $room || $store->session($token . "' OR 1=1 --") !== null) {
        throw new RuntimeException('Session lookup must require the exact token.');
    }
    if ($store->db->getAttribute(PDO::ATTR_EMULATE_PREPARES)) {
        throw new RuntimeException('Native prepared statements must remain enabled.');
    }
    echo "Store tests passed.\n";
} finally {
    $store->db->rollBack();
}
