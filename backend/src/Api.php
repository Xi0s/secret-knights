<?php

declare(strict_types=1);

namespace SecretKnights;

use DomainException;
use PDO;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class Api
{
    private function request(Request $request): array
    {
        if ($request->headers->get('Origin') !== getenv('APP_ORIGIN')) {
            throw new DomainException('Invalid request origin.');
        }
        if ($request->headers->get('Content-Type') !== 'application/json' || strlen($request->getContent()) > 4096) {
            throw new DomainException('Invalid request.');
        }
        $data = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new DomainException('Invalid request.');
        }
        return $data;
    }

    private function name(array $data): string
    {
        $name = trim((string) ($data['name'] ?? ''));
        if (mb_strlen($name) < 1 || mb_strlen($name) > 24 || preg_match('/[\p{C}]/u', $name)) {
            throw new DomainException('Names must be 1 to 24 visible characters.');
        }
        return $name;
    }

    private function response(array $body, ?string $token = null): JsonResponse
    {
        $response = new JsonResponse($body);
        $response->headers->set('Cache-Control', 'no-store');
        if ($token !== null) {
            $secure = str_starts_with((string) getenv('APP_ORIGIN'), 'https://');
            $response->headers->setCookie(Cookie::create(Config::cookieName(), $token, 0, '/', null, $secure, true, false, Cookie::SAMESITE_STRICT));
        }
        return $response;
    }

    private function handle(callable $fn): Response
    {
        try {
            return $fn();
        } catch (DomainException | \JsonException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        } catch (Throwable $e) {
            error_log('API error: ' . get_class($e));
            return new JsonResponse(['error' => 'Request could not be completed.'], 500);
        }
    }

    public function create(Request $request): Response
    {
        return $this->handle(function () use ($request) {
            $data = $this->request($request);
            $name = $this->name($data);
            $store = new Store();
            $store->throttle('create:' . $request->getClientIp(), 20, 3600);
            [$room, $token] = $store->transaction(function () use ($store, $name) {
                $player = bin2hex(random_bytes(16));
                $game = Game::lobby($player, $name);
                $stmt = $store->db->prepare('INSERT INTO rooms (id, state, updated_at) VALUES (?, ?, NOW())');
                $room = null;
                for ($attempt = 0; $attempt < 100; ++$attempt) {
                    $candidate = RoomCode::generate();
                    try {
                        $stmt->execute([$candidate, json_encode($game, JSON_THROW_ON_ERROR)]);
                        $room = $candidate;
                        break;
                    } catch (\PDOException $e) {
                        if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                            throw $e;
                        }
                    }
                }
                if ($room === null) {
                    throw new \RuntimeException('Could not reserve a unique room code.');
                }
                return [$room, $store->createSession($room, $player)];
            });
            return $this->response(['room' => $room], $token);
        });
    }

    public function join(Request $request, string $room): Response
    {
        return $this->handle(function () use ($request, $room) {
            $data = $this->request($request);
            $name = $this->name($data);
            if (!RoomCode::isValid($room)) {
                throw new DomainException('Invalid room.');
            }
            $store = new Store();
            $store->throttle('join:' . $request->getClientIp(), 60, 3600);
            $token = $store->transaction(function () use ($store, $room, $name) {
                $game = $store->lockedGame($room);
                $player = bin2hex(random_bytes(16));
                Game::join($game, $player, $name);
                $store->save($room, $game);
                return $store->createSession($room, $player);
            });
            return $this->response(['room' => $room], $token);
        });
    }

    public function recover(Request $request): Response
    {
        return $this->handle(function () use ($request) {
            $data = $this->request($request);
            $claim = (string) ($data['claim'] ?? '');
            if (!preg_match('/^[a-f0-9]{64}$/D', $claim)) {
                throw new DomainException('Invalid transfer link.');
            }
            $store = new Store();
            $store->throttle('recover:' . $request->getClientIp(), 30, 3600);
            [$room, $token] = $store->transaction(function () use ($store, $claim) {
                $stmt = $store->db->prepare('SELECT room_id, player_id FROM transfers WHERE token_hash = ? AND expires_at > NOW() FOR UPDATE');
                $stmt->execute([Store::hash($claim)]);
                $transfer = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$transfer) {
                    throw new DomainException('This transfer link is invalid or expired.');
                }
                $store->lockedGame($transfer['room_id']);
                $stmt = $store->db->prepare('DELETE FROM sessions WHERE room_id = ? AND player_id = ?');
                $stmt->execute([$transfer['room_id'], $transfer['player_id']]);
                $stmt = $store->db->prepare('DELETE FROM transfers WHERE room_id = ? AND player_id = ?');
                $stmt->execute([$transfer['room_id'], $transfer['player_id']]);
                return [$transfer['room_id'], $store->createSession($transfer['room_id'], $transfer['player_id'])];
            });
            return $this->response(['room' => $room], $token);
        });
    }

    public function session(Request $request): Response
    {
        return $this->handle(function () use ($request) {
            $store = new Store();
            $session = $store->session((string) $request->cookies->get(Config::cookieName(), ''));
            return $this->response(['room' => $session['room_id'] ?? null]);
        });
    }

    public function leave(Request $request): Response
    {
        return $this->handle(function () use ($request) {
            $this->request($request);
            $store = new Store();
            $token = (string) $request->cookies->get(Config::cookieName(), '');
            $session = $store->session($token);
            if (!$session) {
                throw new DomainException('Your seat is no longer available.');
            }
            $store->leave(['room' => $session['room_id'], 'player' => $session['player_id'], 'token' => $token]);
            $response = $this->response(['left' => true]);
            $response->headers->clearCookie(Config::cookieName(), '/', null, str_starts_with((string) getenv('APP_ORIGIN'), 'https://'), true, Cookie::SAMESITE_STRICT);
            return $response;
        });
    }

    public function voice(Request $request): Response
    {
        return $this->handle(function () use ($request) {
            if (Config::transport() === 'polling') {
                throw new DomainException('Voice is disabled in the shared-hosting build.');
            }
            $store = new Store();
            $session = $store->session((string) $request->cookies->get(Config::cookieName(), ''));
            if (!$session) {
                throw new DomainException('Join a room before using voice.');
            }
            $host = (string) getenv('TURN_HOST');
            $secret = (string) getenv('TURN_SECRET');
            if ($host === '' || $secret === '') {
                throw new DomainException('Voice service is not configured.');
            }
            $username = (string) (time() + 3600) . ':' . $session['player_id'];
            return $this->response([
                'urls' => ["turn:$host:3478?transport=udp", "turn:$host:3478?transport=tcp"],
                'username' => $username,
                'credential' => base64_encode(hash_hmac('sha1', $username, $secret, true)),
            ]);
        });
    }

    private function polling(Request $request, bool $action): Response
    {
        return $this->handle(function () use ($request, $action) {
            if (Config::transport() !== 'polling') {
                throw new DomainException('HTTP polling is not enabled.');
            }
            $data = $action ? $this->request($request) : [];
            $store = new Store();
            $token = (string) $request->cookies->get(Config::cookieName(), '');
            $session = $store->session($token);
            if (!$session) {
                return $this->response(['error' => 'Your seat is no longer available.'])->setStatusCode(401);
            }
            $info = ['room' => $session['room_id'], 'player' => $session['player_id'], 'token' => $token];
            $store->throttle(($action ? 'action:' : 'poll:') . $info['room'] . ':' . $info['player'], $action ? 100 : 60, 60);
            if ($action) {
                if (!isset($data['action']) || !is_string($data['action'])) {
                    throw new DomainException('Invalid action.');
                }
                if ($data['action'] === 'transfer') {
                    return $this->response(['type' => 'transfer', 'claim' => $store->transfer($info, (string) ($data['target'] ?? ''))]);
                }
                $store->act($info, $data['action'], $data);
            }
            return $this->response(['type' => 'state', 'state' => $store->state($info)]);
        });
    }

    public function state(Request $request): Response
    {
        return $this->polling($request, false);
    }

    public function action(Request $request): Response
    {
        return $this->polling($request, true);
    }

    public function chat(Request $request): Response
    {
        return $this->handle(function () use ($request) {
            $before = $request->query->get('before');
            if ($before !== null && (!is_string($before) || !preg_match('/^[1-9][0-9]{0,19}$/D', $before))) {
                throw new DomainException('Invalid chat cursor.');
            }
            $store = new Store();
            $session = $store->session((string) $request->cookies->get(Config::cookieName(), ''));
            if (!$session) {
                throw new DomainException('Join a room before viewing chat.');
            }
            $store->throttle('history:' . $session['room_id'] . ':' . $session['player_id'], 60, 60);
            return $this->response($store->chat($session['room_id'], $before));
        });
    }
}
