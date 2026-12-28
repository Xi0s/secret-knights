<?php

declare(strict_types=1);

namespace SecretKnights;

use DomainException;

final class Game
{
    private const MAX_PLAYERS = 20;

    private static function require(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new DomainException($message);
        }
    }

    private static function shuffled(array $items): array
    {
        for ($i = count($items) - 1; $i > 0; --$i) {
            $j = random_int(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
        return $items;
    }

    public static function lobby(string $host, string $name): array
    {
        return [
            'phase' => 'lobby',
            'host' => $host,
            'players' => [$host => self::player($name, random_int(0, self::MAX_PLAYERS - 1))],
            'chat' => [],
            'events' => ['The room has been created.'],
            'version' => 1,
        ];
    }

    public static function player(string $name, int $heraldry): array
    {
        return ['name' => $name, 'heraldry' => $heraldry, 'alive' => true, 'role' => null, 'investigated' => false, 'private' => []];
    }

    private static function assignMissingHeraldry(array &$game): void
    {
        $used = array_column($game['players'], 'heraldry');
        foreach ($game['players'] as &$player) {
            if (!isset($player['heraldry'])) {
                $available = array_values(array_diff(range(0, self::MAX_PLAYERS - 1), $used));
                $player['heraldry'] = $available[0];
                $used[] = $player['heraldry'];
            }
        }
        unset($player);
    }

    public static function join(array &$game, string $id, string $name): void
    {
        self::require($game['phase'] === 'lobby', 'This game has already started.');
        self::require(count($game['players']) < self::MAX_PLAYERS, 'The room is full.');
        foreach ($game['players'] as $player) {
            self::require(mb_strtolower($player['name']) !== mb_strtolower($name), 'That name is already in use.');
        }
        self::assignMissingHeraldry($game);
        $available = array_values(array_diff(range(0, self::MAX_PLAYERS - 1), array_column($game['players'], 'heraldry')));
        $game['players'][$id] = self::player($name, $available[random_int(0, count($available) - 1)]);
        if ($game['host'] === null) {
            $game['host'] = $id;
        }
        self::event($game, "$name joined the room.");
    }

    public static function leave(array &$game, string $id): void
    {
        self::require($game['phase'] === 'lobby', 'You cannot leave while a game is in session.');
        self::require(isset($game['players'][$id]), 'Unknown player.');
        $name = $game['players'][$id]['name'];
        unset($game['players'][$id]);
        if ($game['host'] === $id) {
            $game['host'] = array_key_first($game['players']);
        }
        self::event($game, "$name left the room.");
    }

    private static function event(array &$game, string $message): void
    {
        $game['events'][] = $message;
        $game['events'] = array_slice($game['events'], -100);
    }

    private static function alive(array $game): array
    {
        return array_keys(array_filter($game['players'], fn ($p) => $p['alive']));
    }

    private static function name(array $game, string $id): string
    {
        return $game['players'][$id]['name'];
    }

    public static function start(array &$game, string $actor): void
    {
        self::require($actor === $game['host'] && $game['phase'] === 'lobby', 'Only the host can start a game.');
        $ids = array_keys($game['players']);
        $count = count($ids);
        self::require($count >= 5 && $count <= self::MAX_PLAYERS, 'A game needs 5 to 20 players.');
        $knights = intdiv($count - 3, 2);
        $roles = self::shuffled(array_merge(['king'], array_fill(0, $knights, 'knight'), array_fill(0, $count - $knights - 1, 'peasant')));
        self::assignMissingHeraldry($game);
        foreach ($ids as $i => $id) {
            $game['players'][$id] = array_merge(self::player($game['players'][$id]['name'], $game['players'][$id]['heraldry']), ['role' => $roles[$i]]);
        }
        $deckPlayers = max(10, $count);
        $game['deck'] = self::shuffled(array_merge(
            array_fill(0, (int) round(6 * $deckPlayers / 10), 'peasant'),
            array_fill(0, (int) round(11 * $deckPlayers / 10), 'knight')
        ));
        $game['discard'] = [];
        $game['peasant'] = 0;
        $game['knight'] = 0;
        $game['tracker'] = 0;
        $game['lord'] = $ids[random_int(0, count($ids) - 1)];
        $game['minister'] = null;
        $game['lastLord'] = null;
        $game['lastMinister'] = null;
        $game['specialReturn'] = null;
        $game['votes'] = [];
        $game['lastVotes'] = [];
        $game['hand'] = [];
        $game['winner'] = null;
        $game['power'] = null;
        $game['vetoDenied'] = false;
        $game['phase'] = 'nominate';
        self::event($game, 'A new game has begun.');
    }

    private static function nextAlive(array $game, string $id): string
    {
        $ids = array_keys($game['players']);
        $index = array_search($id, $ids, true);
        for ($step = 1; $step <= count($ids); ++$step) {
            $next = $ids[($index + $step) % count($ids)];
            if ($game['players'][$next]['alive']) {
                return $next;
            }
        }
        throw new DomainException('No living players remain.');
    }

    private static function nextRound(array &$game): void
    {
        $from = $game['specialReturn'] ?? $game['lord'];
        $game['lord'] = self::nextAlive($game, $from);
        $game['specialReturn'] = null;
        $game['minister'] = null;
        $game['votes'] = [];
        $game['hand'] = [];
        $game['power'] = null;
        $game['phase'] = 'nominate';
    }

    private static function refill(array &$game): void
    {
        if (count($game['deck']) < 3) {
            $game['deck'] = self::shuffled(array_merge($game['deck'], $game['discard']));
            $game['discard'] = [];
        }
    }

    private static function end(array &$game, string $winner, string $reason): void
    {
        $game['winner'] = $winner;
        $game['phase'] = 'game_over';
        self::event($game, $reason);
    }

    private static function royalistOffset(array $game): int
    {
        return count($game['players']) > 10 ? 1 : 0;
    }

    private static function enact(array &$game, string $policy, bool $chaos = false): void
    {
        ++$game[$policy];
        $game['tracker'] = 0;
        self::event($game, ($policy === 'peasant' ? 'Parliamentarian' : 'Royalist') . ' policy enacted' . ($chaos ? ' by chaos.' : '.'));
        if ($game['peasant'] >= 5) {
            self::end($game, 'peasant', 'Parliament wins by enacting five policies.');
            return;
        }
        $offset = self::royalistOffset($game);
        if ($game['knight'] >= 6 + $offset) {
            self::end($game, 'knight', 'The royalists win by enacting ' . (6 + $offset) . ' policies.');
            return;
        }
        self::refill($game);
        $count = count($game['players']);
        if ($policy === 'peasant' && !$chaos && $count >= 9 && ($game['peasant'] === 3 || ($count > 14 && $game['peasant'] === 4))) {
            $game['phase'] = 'beheading';
            self::event($game, 'The King must secretly choose a player to behead.');
            return;
        }
        if ($policy === 'knight' && !$chaos) {
            $track = $count <= 6
                ? [null, null, 'peek', 'execute', 'execute']
                : ($count <= 8 ? [null, 'investigate', 'special', 'execute', 'execute'] : ['investigate', 'investigate', 'special', 'execute', 'execute']);
            if ($offset) {
                array_unshift($track, 'investigate');
            }
            $power = $track[$game['knight'] - 1];
            if ($power !== null) {
                $game['power'] = $power;
                $game['phase'] = 'executive';
                return;
            }
        }
        self::nextRound($game);
    }

    private static function failedGovernment(array &$game): void
    {
        ++$game['tracker'];
        if ($game['tracker'] >= 3) {
            self::refill($game);
            $policy = array_shift($game['deck']);
            $game['lastLord'] = $game['lastMinister'] = null;
            self::enact($game, $policy, true);
        } else {
            self::nextRound($game);
        }
    }

    public static function act(array &$game, string $actor, string $action, array $data = []): void
    {
        self::require(isset($game['players'][$actor]), 'Unknown player.');
        $player = &$game['players'][$actor];
        if ($action === 'chat') {
            self::require($player['alive'] || in_array($game['phase'], ['lobby', 'game_over'], true), 'Eliminated players cannot send messages.');
            self::require(!in_array($game['phase'], ['lord_discard', 'minister_enact', 'veto'], true), 'Chat is disabled during legislation.');
            $text = trim((string) ($data['text'] ?? ''));
            self::require($text !== '' && mb_strlen($text) <= 500, 'Messages must contain 1 to 500 characters.');
            $game['chat'][] = ['name' => $player['name'], 'text' => $text];
            return;
        }
        if ($action === 'start') {
            self::start($game, $actor);
            return;
        }
        if ($action === 'rematch') {
            self::require($actor === $game['host'] && $game['phase'] === 'game_over', 'Only the host can return to the lobby.');
            self::assignMissingHeraldry($game);
            foreach ($game['players'] as &$p) {
                $p = self::player($p['name'], $p['heraldry']);
            }
            unset($p);
            $game['phase'] = 'lobby';
            self::event($game, 'The host returned everyone to the lobby.');
            return;
        }
        self::require($player['alive'], 'Eliminated players cannot take game actions.');
        $target = (string) ($data['target'] ?? '');
        switch ($action) {
            case 'nominate':
                self::require($game['phase'] === 'nominate' && $actor === $game['lord'], 'Only the current Lord can nominate.');
                self::require(isset($game['players'][$target]) && $game['players'][$target]['alive'] && $target !== $actor, 'Choose another living player.');
                self::require($target !== $game['lastMinister'], 'The last elected Minister is term-limited.');
                self::require(count(self::alive($game)) <= 5 || $target !== $game['lastLord'], 'The last elected Lord is term-limited.');
                $game['minister'] = $target;
                $game['votes'] = [];
                $game['phase'] = 'vote';
                self::event($game, self::name($game, $actor) . ' nominated ' . self::name($game, $target) . ' as Minister.');
                break;
            case 'vote':
                self::require($game['phase'] === 'vote' && !array_key_exists($actor, $game['votes']), 'You cannot vote now.');
                self::require(isset($data['yes']) && is_bool($data['yes']), 'Choose a valid vote.');
                $game['votes'][$actor] = $data['yes'];
                if (count($game['votes']) === count(self::alive($game))) {
                    $game['lastVotes'] = $game['votes'];
                    $yes = count(array_filter($game['votes']));
                    if ($yes <= count($game['votes']) / 2) {
                        self::event($game, 'The election failed.');
                        self::failedGovernment($game);
                        break;
                    }
                    $game['lastLord'] = $game['lord'];
                    $game['lastMinister'] = $game['minister'];
                    self::event($game, 'The government was elected.');
                    if ($game['knight'] >= 3 + self::royalistOffset($game) && $game['players'][$game['minister']]['role'] === 'king') {
                        self::end($game, 'knight', 'The King was elected Minister. The royalists win.');
                        break;
                    }
                    if ($game['knight'] >= 3 + self::royalistOffset($game)) {
                        self::event($game, self::name($game, $game['minister']) . ' is not the King.');
                    }
                    self::refill($game);
                    $game['hand'] = array_splice($game['deck'], 0, 3);
                    $game['phase'] = 'lord_discard';
                }
                break;
            case 'discard':
                self::require($game['phase'] === 'lord_discard' && $actor === $game['lord'], 'Only the Lord can discard a policy.');
                $index = $data['index'] ?? null;
                self::require(is_int($index) && $index >= 0 && $index < 3, 'Choose a valid policy.');
                $game['discard'][] = array_splice($game['hand'], $index, 1)[0];
                $game['phase'] = 'minister_enact';
                break;
            case 'enact':
                self::require($game['phase'] === 'minister_enact' && $actor === $game['minister'], 'Only the Minister can enact a policy.');
                $index = $data['index'] ?? null;
                self::require(is_int($index) && $index >= 0 && $index < 2, 'Choose a valid policy.');
                $policy = $game['hand'][$index];
                $game['discard'][] = $game['hand'][1 - $index];
                $game['hand'] = [];
                self::enact($game, $policy);
                break;
            case 'request_veto':
                self::require($game['phase'] === 'minister_enact' && $actor === $game['minister'] && $game['knight'] >= 5 + self::royalistOffset($game) && empty($game['vetoDenied']), 'Veto is not available.');
                $game['phase'] = 'veto';
                break;
            case 'veto':
                self::require($game['phase'] === 'veto' && $actor === $game['lord'] && isset($data['yes']) && is_bool($data['yes']), 'Only the Lord can answer the veto.');
                if ($data['yes']) {
                    $game['discard'] = array_merge($game['discard'], $game['hand']);
                    $game['hand'] = [];
                    self::event($game, 'The government agreed to a veto.');
                    self::refill($game);
                    self::failedGovernment($game);
                } else {
                    $game['vetoDenied'] = true;
                    $game['phase'] = 'minister_enact';
                    self::event($game, 'The Lord refused the veto.');
                }
                break;
            case 'power':
                self::require($game['phase'] === 'executive' && $actor === $game['lord'], 'Only the Lord can use the power.');
                $power = $game['power'];
                if ($power === 'peek') {
                    $player['private'][] = 'The next policies are: ' . implode(', ', array_map(fn ($policy) => $policy === 'peasant' ? 'Parliamentarian' : 'Royalist', array_slice($game['deck'], 0, 3))) . '.';
                    self::event($game, self::name($game, $actor) . ' looked at the next three policies.');
                    self::nextRound($game);
                    break;
                }
                self::require(isset($game['players'][$target]) && $game['players'][$target]['alive'] && $target !== $actor, 'Choose another living player.');
                if ($power === 'investigate') {
                    self::require(!$game['players'][$target]['investigated'], 'That player has already been investigated.');
                    $game['players'][$target]['investigated'] = true;
                    $loyalty = $game['players'][$target]['role'] === 'peasant' ? 'Parliamentarian' : 'Royalist';
                    $player['private'][] = self::name($game, $target) . ' has ' . $loyalty . ' loyalty.';
                    self::event($game, self::name($game, $actor) . ' investigated ' . self::name($game, $target) . '.');
                    self::nextRound($game);
                } elseif ($power === 'special') {
                    $game['specialReturn'] = $game['lord'];
                    $game['lord'] = $target;
                    $game['minister'] = null;
                    $game['votes'] = [];
                    $game['phase'] = 'nominate';
                    self::event($game, self::name($game, $target) . ' was chosen for a special election.');
                } elseif ($power === 'execute') {
                    $game['players'][$target]['alive'] = false;
                    self::event($game, self::name($game, $target) . ' was executed.');
                    if ($game['players'][$target]['role'] === 'king') {
                        self::end($game, 'peasant', 'The King was executed. Parliament wins.');
                    } else {
                        self::nextRound($game);
                    }
                }
                break;
            case 'behead':
                self::require($game['phase'] === 'beheading' && $player['role'] === 'king', 'You cannot behead a player now.');
                self::require(isset($game['players'][$target]) && $game['players'][$target]['alive'] && $target !== $actor, 'Choose another living player.');
                $game['players'][$target]['alive'] = false;
                self::event($game, self::name($game, $target) . ' was secretly beheaded.');
                self::nextRound($game);
                break;
            default:
                throw new DomainException('Unknown action.');
        }
        if ($game['phase'] !== 'minister_enact' && $game['phase'] !== 'veto') {
            $game['vetoDenied'] = false;
        }
    }

    public static function view(array $game, string $actor): array
    {
        self::require(isset($game['players'][$actor]), 'Unknown player.');
        self::assignMissingHeraldry($game);
        $self = $game['players'][$actor];
        $players = [];
        foreach ($game['players'] as $id => $player) {
            $visible = ['id' => $id, 'name' => $player['name'], 'heraldry' => $player['heraldry'], 'alive' => $player['alive'], 'investigated' => $player['investigated']];
            if ($game['phase'] === 'game_over') {
                $visible['role'] = $player['role'];
            } elseif ($self['role'] === 'knight' && in_array($player['role'], ['knight', 'king'], true)) {
                $visible['knownRole'] = $player['role'];
            }
            $players[] = $visible;
        }
        $view = [
            'phase' => $game['phase'], 'host' => $game['host'], 'me' => $actor,
            'players' => $players, 'role' => $self['role'], 'private' => $self['private'],
            'events' => $game['events'], 'chat' => $game['chat'], 'version' => $game['version'],
            'deckRemaining' => count($game['deck'] ?? []), 'burntCount' => count($game['discard'] ?? []),
        ];
        if ($game['phase'] !== 'lobby') {
            foreach (['peasant', 'knight', 'tracker', 'lord', 'minister', 'lastLord', 'lastMinister', 'lastVotes', 'winner', 'power'] as $key) {
                $view[$key] = $game[$key];
            }
            $view['voted'] = array_keys($game['votes']);
            $view['vetoDenied'] = $game['vetoDenied'] ?? false;
            if (($game['phase'] === 'lord_discard' && $actor === $game['lord']) || ($game['phase'] === 'minister_enact' && $actor === $game['minister'])) {
                $view['hand'] = $game['hand'];
            }
        }
        return $view;
    }
}
