<?php

declare(strict_types=1);

use SecretKnights\RoomCode;

require dirname(__DIR__) . '/src/RoomCode.php';

for ($i = 0; $i < 100; ++$i) {
    $code = RoomCode::generate();
    if (!preg_match('/^[a-z]{3,12}-[a-z]{3,12}$/D', $code) || !RoomCode::isValid($code)) {
        throw new RuntimeException('Generated room codes must contain two lowercase words.');
    }
}

if (!RoomCode::isValid(str_repeat('a', 32)) || !RoomCode::isValid('silver-knight')) {
    throw new RuntimeException('Room codes must accept both new word pairs and existing hex links.');
}

foreach (['silver', 'silver-knight-extra', 'AABBCCDDEEFF00112233445566778899', 'bad code'] as $invalid) {
    if (RoomCode::isValid($invalid)) {
        throw new RuntimeException('Invalid room code was accepted.');
    }
}

echo "Room code tests passed.\n";
