<?php

declare(strict_types=1);

namespace SecretKnights;

use PDO;
use DomainException;
use Throwable;

final class Store
{
    public PDO $db;

    public function __construct()
    {
        Config::validate();
        $this->db = new PDO((string) getenv('DATABASE_URL'), (string) getenv('DATABASE_USER'), (string) getenv('DATABASE_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function token(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function transaction(callable $fn): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $fn();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function createSession(string $room, string $player): string
    {
        $token = self::token();
        $stmt = $this->db->prepare('INSERT INTO sessions (token_hash, room_id, player_id) VALUES (?, ?, ?)');
        $stmt->execute([self::hash($token), $room, $player]);
        return $token;
    }

    public function session(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT s.room_id, s.player_id FROM sessions s JOIN rooms r ON r.id = s.room_id WHERE s.token_hash = ? AND r.updated_at > NOW() - INTERVAL 24 HOUR');
        $stmt->execute([self::hash($token)]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function lockedGame(string $room): array
    {
        $stmt = $this->db->prepare('SELECT state FROM rooms WHERE id = ? AND updated_at > NOW() - INTERVAL 24 HOUR FOR UPDATE');
        $stmt->execute([$room]);
        $json = $stmt->fetchColumn();
        if ($json === false) {
            throw new DomainException('Room not found or expired.');
        }
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function save(string $room, array $game): void
    {
        ++$game['version'];
        $stmt = $this->db->prepare('UPDATE rooms SET state = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([json_encode($game, JSON_THROW_ON_ERROR), $room]);
    }

    public function game(string $room): ?array
    {
        $stmt = $this->db->prepare('SELECT state FROM rooms WHERE id = ? AND updated_at > NOW() - INTERVAL 24 HOUR');
        $stmt->execute([$room]);
        $json = $stmt->fetchColumn();
        return $json === false ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function authenticatedGame(array $info): array
    {
        $game = $this->lockedGame($info['room']);
        $session = $this->session($info['token']);
        if (!$session || $session['room_id'] !== $info['room'] || $session['player_id'] !== $info['player']
            || !isset($game['players'][$info['player']])) {
            throw new DomainException('Your seat has been transferred or removed.');
        }
        return $game;
    }

    public function state(array $info): array
    {
        return $this->transaction(function () use ($info) {
            $game = $this->authenticatedGame($info);
            $view = Game::view($game, $info['player']);
            $chat = $this->chat($info['room']);
            $view['chat'] = $chat['messages'];
            $view['hasOlderChat'] = $chat['hasMore'];
            $view['voice'] = [];
            return $view;
        });
    }

    public function leave(array $info): void
    {
        $this->transaction(function () use ($info) {
            $game = $this->authenticatedGame($info);
            Game::leave($game, $info['player']);
            $stmt = $this->db->prepare('DELETE FROM sessions WHERE room_id = ? AND player_id = ?');
            $stmt->execute([$info['room'], $info['player']]);
            $stmt = $this->db->prepare('DELETE FROM transfers WHERE room_id = ? AND player_id = ?');
            $stmt->execute([$info['room'], $info['player']]);
            $this->save($info['room'], $game);
        });
    }

    public function act(array $info, string $action, array $data): void
    {
        if ($action === 'chat') {
            $this->throttle('chat:' . $info['room'] . ':' . $info['player'], 20, 60);
        }
        $this->transaction(function () use ($info, $action, $data) {
            $game = $this->authenticatedGame($info);
            if ($action === 'remove') {
                $target = (string) ($data['target'] ?? '');
                if ($game['phase'] !== 'lobby' || $info['player'] !== $game['host'] || $target === $game['host'] || !isset($game['players'][$target])) {
                    throw new DomainException('Only the host can remove another player in the lobby.');
                }
                $name = $game['players'][$target]['name'];
                unset($game['players'][$target]);
                $game['events'][] = $name . ' was removed from the room.';
                $stmt = $this->db->prepare('DELETE FROM sessions WHERE room_id = ? AND player_id = ?');
                $stmt->execute([$info['room'], $target]);
                $stmt = $this->db->prepare('DELETE FROM transfers WHERE room_id = ? AND player_id = ?');
                $stmt->execute([$info['room'], $target]);
            } else {
                Game::act($game, $info['player'], $action, $data);
                if ($action === 'chat') {
                    $message = array_pop($game['chat']);
                    $stmt = $this->db->prepare('INSERT INTO chat_messages (room_id, name, message) VALUES (?, ?, ?)');
                    $stmt->execute([$info['room'], $message['name'], $message['text']]);
                }
            }
            $this->save($info['room'], $game);
        });
    }

    public function transfer(array $info, string $target): string
    {
        return $this->transaction(function () use ($info, $target) {
            $game = $this->authenticatedGame($info);
            if ($game['host'] !== $info['player'] || !isset($game['players'][$target])) {
                throw new DomainException('Only the host can transfer an existing seat.');
            }
            $claim = self::token();
            $stmt = $this->db->prepare('DELETE FROM transfers WHERE room_id = ? AND player_id = ?');
            $stmt->execute([$info['room'], $target]);
            $stmt = $this->db->prepare('INSERT INTO transfers (token_hash, room_id, player_id, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))');
            $stmt->execute([self::hash($claim), $info['room'], $target]);
            return $claim;
        });
    }

    public function chat(string $room, ?string $before = null): array
    {
        $sql = 'SELECT CAST(id AS CHAR) AS id, name, message AS text FROM chat_messages WHERE room_id = ?';
        $params = [$room];
        if ($before !== null) {
            $sql .= ' AND chat_messages.id < ?';
            $params[] = $before;
        }
        $sql .= ' ORDER BY chat_messages.id DESC LIMIT 101';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($messages) > 100;
        return ['messages' => array_reverse(array_slice($messages, 0, 100)), 'hasMore' => $hasMore];
    }

    public function throttle(string $key, int $limit, int $seconds): void
    {
        $key = self::hash($key);
        $stmt = $this->db->prepare('INSERT INTO rate_limits (id, count, expires_at) VALUES (?, 1, DATE_ADD(NOW(), INTERVAL ? SECOND)) ON DUPLICATE KEY UPDATE count = IF(expires_at <= NOW(), 1, count + 1), expires_at = IF(expires_at <= NOW(), VALUES(expires_at), expires_at)');
        $stmt->execute([$key, $seconds]);
        $stmt = $this->db->prepare('SELECT count FROM rate_limits WHERE id = ?');
        $stmt->execute([$key]);
        if ((int) $stmt->fetchColumn() > $limit) {
            throw new DomainException('Too many requests. Please try again later.');
        }
    }
}
