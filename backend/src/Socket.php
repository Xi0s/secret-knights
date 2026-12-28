<?php

declare(strict_types=1);

namespace SecretKnights;

use DomainException;
use SplObjectStorage;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;

final class Socket
{
    private SplObjectStorage $clients;

    public function __construct(private Store $store)
    {
        $this->clients = new SplObjectStorage();
    }

    public function onOpen(TcpConnection $conn, Request $request): void
    {
        $token = (string) $request->cookie(Config::cookieName(), '');
        if ($request->path() !== Config::basePath() . 'socket'
            || $request->header('origin') !== getenv('APP_ORIGIN')
            || !($session = $this->store->session($token))) {
            $conn->close();
            return;
        }
        foreach ($this->clients as $existing) {
            $info = $this->clients[$existing];
            if ($info['room'] === $session['room_id'] && $info['player'] === $session['player_id']) {
                $this->send($existing, ['type' => $this->store->session($info['token']) ? 'replaced' : 'revoked']);
                $existing->close();
            }
        }
        $this->clients[$conn] = [
            'token' => $token, 'room' => $session['room_id'], 'player' => $session['player_id'],
            'voice' => false, 'times' => [],
        ];
        $this->broadcast($session['room_id']);
    }

    public function onMessage(TcpConnection $from, $message): void
    {
        if (!$this->clients->contains($from)) {
            $from->close();
            return;
        }
        $info = $this->clients[$from];
        try {
            $session = $this->store->session($info['token']);
            if (!$session || $session['player_id'] !== $info['player'] || $session['room_id'] !== $info['room']) {
                $from->close();
                return;
            }
            $now = microtime(true);
            $info['times'] = array_values(array_filter($info['times'], fn ($time) => $time > $now - 10));
            if (count($info['times']) >= 100 || strlen((string) $message) > 32768) {
                throw new DomainException('Too many messages or message too large.');
            }
            $info['times'][] = $now;
            $this->clients[$from] = $info;
            $data = json_decode((string) $message, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !is_string($data['action'] ?? null)) {
                throw new DomainException('Invalid message.');
            }
            $action = $data['action'];
            if ($action === 'voice_join' || $action === 'voice_leave') {
                $game = $this->store->game($info['room']);
                if (!$game || !isset($game['players'][$info['player']])) {
                    throw new DomainException('Room not found.');
                }
                if ($action === 'voice_join' && $this->legislating($game)) {
                    throw new DomainException('Voice is disabled during legislation.');
                }
                $info['voice'] = $action === 'voice_join';
                $this->clients[$from] = $info;
                $this->broadcast($info['room']);
                return;
            }
            if ($action === 'signal') {
                $this->signal($from, $info, $data);
                return;
            }
            if ($action === 'transfer') {
                $this->transfer($from, $info, $data);
                return;
            }
            if ($action === 'chat') {
                $this->store->throttle('chat:' . $info['room'] . ':' . $info['player'], 20, 60);
            }
            $this->store->transaction(function () use ($info, $action, $data) {
                $game = $this->store->lockedGame($info['room']);
                $session = $this->store->session($info['token']);
                if (!$session || $session['room_id'] !== $info['room'] || $session['player_id'] !== $info['player']) {
                    throw new DomainException('Your seat has been transferred or removed.');
                }
                if ($action === 'remove') {
                    $target = (string) ($data['target'] ?? '');
                    if ($game['phase'] !== 'lobby' || $info['player'] !== $game['host'] || $target === $game['host'] || !isset($game['players'][$target])) {
                        throw new DomainException('Only the host can remove another player in the lobby.');
                    }
                    $name = $game['players'][$target]['name'];
                    unset($game['players'][$target]);
                    $game['events'][] = $name . ' was removed from the room.';
                    $stmt = $this->store->db->prepare('DELETE FROM sessions WHERE room_id = ? AND player_id = ?');
                    $stmt->execute([$info['room'], $target]);
                    $stmt = $this->store->db->prepare('DELETE FROM transfers WHERE room_id = ? AND player_id = ?');
                    $stmt->execute([$info['room'], $target]);
                } else {
                    Game::act($game, $info['player'], $action, $data);
                    if ($action === 'chat') {
                        $message = array_pop($game['chat']);
                        $stmt = $this->store->db->prepare('INSERT INTO chat_messages (room_id, name, message) VALUES (?, ?, ?)');
                        $stmt->execute([$info['room'], $message['name'], $message['text']]);
                    }
                }
                $this->store->save($info['room'], $game);
            });
            $this->broadcast($info['room']);
        } catch (DomainException | \JsonException $e) {
            $this->send($from, ['type' => 'error', 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log('Socket error: ' . get_class($e));
            $this->send($from, ['type' => 'error', 'message' => 'The action could not be completed.']);
        }
    }

    private function legislating(array $game): bool
    {
        return in_array($game['phase'], ['lord_discard', 'minister_enact', 'veto'], true);
    }

    private function transfer(TcpConnection $from, array $info, array $data): void
    {
        $target = (string) ($data['target'] ?? '');
        $claim = $this->store->transaction(function () use ($info, $target) {
            $game = $this->store->lockedGame($info['room']);
            if ($game['host'] !== $info['player'] || !isset($game['players'][$target])) {
                throw new DomainException('Only the host can transfer an existing seat.');
            }
            $claim = Store::token();
            $stmt = $this->store->db->prepare('DELETE FROM transfers WHERE room_id = ? AND player_id = ?');
            $stmt->execute([$info['room'], $target]);
            $stmt = $this->store->db->prepare('INSERT INTO transfers (token_hash, room_id, player_id, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))');
            $stmt->execute([Store::hash($claim), $info['room'], $target]);
            return $claim;
        });
        $this->send($from, ['type' => 'transfer', 'claim' => $claim]);
    }

    private function signal(TcpConnection $from, array $info, array $data): void
    {
        $game = $this->store->game($info['room']);
        if (!$game || $this->legislating($game) || !$info['voice']) {
            throw new DomainException('Voice signaling is not available.');
        }
        $target = $data['target'] ?? null;
        $signal = $data['signal'] ?? null;
        if (!is_string($target) || !is_array($signal) || !in_array($signal['type'] ?? null, ['offer', 'answer', 'candidate'], true)) {
            throw new DomainException('Invalid voice signal.');
        }
        foreach ($this->clients as $peer) {
            $other = $this->clients[$peer];
            if ($other['room'] === $info['room'] && $other['player'] === $target && $other['voice'] && $this->store->session($other['token'])) {
                $this->send($peer, ['type' => 'signal', 'from' => $info['player'], 'signal' => $signal]);
                return;
            }
        }
        throw new DomainException('Voice participant is no longer connected.');
    }

    private function send(TcpConnection $client, array $message): void
    {
        $client->send(json_encode($message, JSON_THROW_ON_ERROR));
    }

    private function broadcast(string $room): void
    {
        $game = $this->store->game($room);
        if (!$game) {
            return;
        }
        $chat = $this->store->chat($room);
        $voice = [];
        foreach ($this->clients as $client) {
            $info = $this->clients[$client];
            if ($info['room'] === $room && $info['voice'] && $this->store->session($info['token'])) {
                $voice[] = $info['player'];
            }
        }
        foreach ($this->clients as $client) {
            $info = $this->clients[$client];
            if ($info['room'] !== $room) {
                continue;
            }
            if (!$this->store->session($info['token']) || !isset($game['players'][$info['player']])) {
                $client->close();
                continue;
            }
            $view = Game::view($game, $info['player']);
            $view['chat'] = $chat['messages'];
            $view['hasOlderChat'] = $chat['hasMore'];
            $view['voice'] = $this->legislating($game) ? [] : $voice;
            $this->send($client, ['type' => 'state', 'state' => $view]);
        }
    }

    public function onClose(TcpConnection $conn): void
    {
        if ($this->clients->contains($conn)) {
            $room = $this->clients[$conn]['room'];
            $this->clients->detach($conn);
            $this->broadcast($room);
        }
    }

    public function onError(TcpConnection $conn, int $code, string $message): void
    {
        error_log("WebSocket connection error: $code");
        $conn->close();
    }
}
