<?php

declare(strict_types=1);

use SecretKnights\Api;
use SecretKnights\Config;
use SecretKnights\Game;
use SecretKnights\Store;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (Config::transport() !== 'polling') {
    throw new RuntimeException('Run with APP_TRANSPORT=polling and an initialized test database.');
}
$store = new Store();
$api = new Api();
$room = bin2hex(random_bytes(16));
$hostRoom = bin2hex(random_bytes(16));
$game = Game::lobby('p0', 'Host');
for ($i = 1; $i < 6; ++$i) {
    Game::join($game, "p$i", "Player $i");
}
$stmt = $store->db->prepare('INSERT INTO rooms (id, state, updated_at) VALUES (?, ?, NOW() - INTERVAL 1 HOUR)');
$stmt->execute([$room, json_encode($game, JSON_THROW_ON_ERROR)]);
$tokens = [];
$request = static function (string $method, ?string $token, array $data = [], bool $origin = true): Request {
    return Request::create('/api/' . ($method === 'POST' ? 'action' : 'state'), $method, [],
        $token === null ? [] : [Config::cookieName() => $token], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => $origin ? getenv('APP_ORIGIN') : 'https://other.example.com',
        ], json_encode($data, JSON_THROW_ON_ERROR));
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
try {
    for ($i = 0; $i < 6; ++$i) {
        $tokens["p$i"] = $store->createSession($room, "p$i");
    }
    $timestamp = $store->db->query("SELECT updated_at FROM rooms WHERE id = '$room'")->fetchColumn();
    $response = $api->state($request('GET', $tokens['p0']));
    $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $check($response->getStatusCode() === 200 && $body['state']['me'] === 'p0' && $body['state']['voice'] === [], 'Polling must return the authenticated seat and no voice peers.');
    $check($response->headers->get('Cache-Control') === 'no-store, private', 'Private polling responses must not be cached.');
    $check($timestamp === $store->db->query("SELECT updated_at FROM rooms WHERE id = '$room'")->fetchColumn(), 'Polling must not extend inactivity expiry.');
    $check($api->state($request('GET', null))->getStatusCode() === 401, 'Unauthenticated polling must be rejected.');
    $check($api->action($request('POST', $tokens['p0'], ['action' => 'start'], false))->getStatusCode() === 400, 'Cross-origin actions must be rejected.');
    $check($store->game($room)['phase'] === 'lobby', 'A rejected action must not change the game.');
    $response = $api->action($request('POST', $tokens['p0'], ['action' => 'chat', 'text' => 'Hello court']));
    $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $check($response->getStatusCode() === 200 && $body['state']['chat'][0]['text'] === 'Hello court', 'HTTP chat must be persisted and returned.');
    $claim = $store->transfer(['room' => $room, 'player' => 'p0', 'token' => $tokens['p0']], 'p5');
    $check($api->leave($request('POST', $tokens['p5'], [], false))->getStatusCode() === 400, 'Cross-origin leave requests must be rejected.');
    $check($store->session($tokens['p5']) !== null, 'A rejected leave must retain the session.');
    $response = $api->leave($request('POST', $tokens['p5']));
    $check($response->getStatusCode() === 200 && $store->session($tokens['p5']) === null && !isset($store->game($room)['players']['p5']), 'Leaving must remove the player and revoke the session.');
    $cookies = $response->headers->getCookies();
    $check(count($cookies) === 1 && $cookies[0]->getName() === Config::cookieName() && $cookies[0]->isCleared(), 'Leaving must clear the session cookie.');
    $check($api->recover($request('POST', null, ['claim' => $claim]))->getStatusCode() === 400, 'Leaving must revoke pending transfers.');
    $response = $api->join($request('POST', null, ['name' => 'Player 5']), $room);
    $check($response->getStatusCode() === 200, 'A player must be able to rejoin after leaving.');
    $rejoinedToken = $response->headers->getCookies()[0]->getValue();
    $rejoined = array_diff(array_keys($store->game($room)['players']), array_keys($tokens));
    $rejoined = array_values($rejoined)[0];
    $check($api->action($request('POST', $tokens['p1'], ['action' => 'remove', 'target' => $rejoined]))->getStatusCode() === 400, 'Only the host may remove players.');
    $check($api->action($request('POST', $tokens['p0'], ['action' => 'remove', 'target' => $rejoined]))->getStatusCode() === 200, 'The host must be able to remove a lobby seat.');
    $check($api->state($request('GET', $rejoinedToken))->getStatusCode() === 401, 'Removed seats must stop receiving updates.');
    $check($api->action($request('POST', $tokens['p0'], ['action' => 'start']))->getStatusCode() === 200, 'HTTP must start a game with five players.');
    $check($api->leave($request('POST', $tokens['p1']))->getStatusCode() === 400 && $store->session($tokens['p1']) !== null && isset($store->game($room)['players']['p1']), 'Leaving a running game must fail without revoking the seat.');
    $game = $store->game($room);
    $lord = $game['lord'];
    $minister = $lord === 'p1' ? 'p2' : 'p1';
    $check($api->action($request('POST', $tokens[$lord], ['action' => 'nominate', 'target' => $minister]))->getStatusCode() === 200, 'HTTP must nominate a Minister.');
    foreach (array_slice($tokens, 0, 5) as $token) {
        $check($api->action($request('POST', $token, ['action' => 'vote', 'yes' => true]))->getStatusCode() === 200, 'HTTP must accept living players votes.');
    }
    $game = $store->game($room);
    $check($game['phase'] === 'lord_discard', 'A successful HTTP election must enter legislation.');
    $check($api->action($request('POST', $tokens['p0'], ['action' => 'chat', 'text' => 'Forbidden']))->getStatusCode() === 400, 'HTTP chat must be unavailable during legislation.');
    foreach (array_slice($tokens, 0, 5, true) as $player => $token) {
        $response = $api->state($request('GET', $token));
        $view = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['state'];
        $expected = Game::view($game, $player);
        foreach ($expected as $key => $value) {
            if ($key !== 'chat') {
                $check($view[$key] === $value, "Polling leaked or changed player-specific $key.");
            }
        }
    }
    $check($api->action($request('POST', $tokens[$lord], ['action' => 'discard', 'index' => 0]))->getStatusCode() === 200, 'The Lord must be able to discard over HTTP.');
    $check($api->action($request('POST', $tokens[$minister], ['action' => 'enact', 'index' => 0]))->getStatusCode() === 200, 'The Minister must be able to enact over HTTP.');
    $response = $api->action($request('POST', $tokens['p0'], ['action' => 'transfer', 'target' => 'p1']));
    $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $check($response->getStatusCode() === 200 && $body['type'] === 'transfer' && strlen($body['claim']) === 64, 'HTTP must create seat-transfer links.');
    $check($api->action($request('POST', $tokens['p1'], ['action' => 'transfer', 'target' => 'p0']))->getStatusCode() === 400, 'Non-hosts must not transfer seats.');
    $stmt = $store->db->prepare('DELETE FROM sessions WHERE token_hash = ?');
    $stmt->execute([Store::hash($tokens['p1'])]);
    $check($api->action($request('POST', $tokens['p1'], ['action' => 'chat', 'text' => 'Revoked']))->getStatusCode() === 401, 'Revoked seats must not act.');
    try {
        $store->transfer(['room' => $room, 'player' => 'p0', 'token' => $tokens['p1']], 'p2');
        throw new LogicException('Transfer accepted mismatched/revoked credentials.');
    } catch (DomainException) {
    }
    $check($api->voice($request('GET', $tokens['p0']))->getStatusCode() === 400, 'Shared hosting must not issue TURN credentials.');
    $hostGame = Game::lobby('host', 'Host');
    Game::join($hostGame, 'guest', 'Guest');
    $stmt = $store->db->prepare('INSERT INTO rooms (id, state, updated_at) VALUES (?, ?, NOW())');
    $stmt->execute([$hostRoom, json_encode($hostGame, JSON_THROW_ON_ERROR)]);
    $hostToken = $store->createSession($hostRoom, 'host');
    $guestToken = $store->createSession($hostRoom, 'guest');
    $check($api->leave($request('POST', $hostToken))->getStatusCode() === 200 && $store->game($hostRoom)['host'] === 'guest', 'Leaving as host must hand over the room.');
    $check($api->leave($request('POST', $guestToken))->getStatusCode() === 200 && $store->game($hostRoom)['host'] === null, 'The last player must be able to leave.');
    $check($api->join($request('POST', null, ['name' => 'Host']), $hostRoom)->getStatusCode() === 200, 'An invitation must still work after everyone leaves.');
    $hostGame = $store->game($hostRoom);
    $check(count($hostGame['players']) === 1 && isset($hostGame['players'][$hostGame['host']]), 'The first player back must become host.');
    $stmt = $store->db->prepare('UPDATE rooms SET updated_at = NOW() - INTERVAL 25 HOUR WHERE id = ?');
    $stmt->execute([$room]);
    $check($api->state($request('GET', $tokens['p0']))->getStatusCode() === 401, 'Expired rooms must not be kept alive by polling.');
    echo "HTTP polling gameplay tests passed.\n";
} finally {
    $stmt = $store->db->prepare('DELETE FROM rooms WHERE id = ?');
    $stmt->execute([$room]);
    $stmt->execute([$hostRoom]);
    foreach (array_keys($tokens) as $player) {
        foreach (['poll:', 'action:', 'chat:'] as $prefix) {
            $stmt = $store->db->prepare('DELETE FROM rate_limits WHERE id = ?');
            $stmt->execute([Store::hash($prefix . $room . ':' . $player)]);
        }
    }
}
