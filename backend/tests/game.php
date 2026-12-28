<?php

declare(strict_types=1);

use SecretKnights\Game;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $fn, string $message): void
{
    try {
        $fn();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException($message);
}

function game(int $count = 5): array
{
    $game = Game::lobby('p0', 'Player 0');
    for ($i = 1; $i < $count; ++$i) {
        Game::join($game, "p$i", "Player $i");
    }
    Game::start($game, 'p0');
    return $game;
}

function nominate(array &$game): string
{
    $lord = $game['lord'];
    foreach ($game['players'] as $id => $player) {
        if ($id !== $lord && $player['alive'] && $id !== $game['lastMinister'] && (count(array_filter($game['players'], fn ($p) => $p['alive'])) <= 5 || $id !== $game['lastLord'])) {
            Game::act($game, $lord, 'nominate', ['target' => $id]);
            return $id;
        }
    }
    throw new RuntimeException('No eligible candidate.');
}

function vote(array &$game, bool $yes): void
{
    foreach ($game['players'] as $id => $player) {
        if ($player['alive']) {
            Game::act($game, $id, 'vote', ['yes' => $yes]);
        }
    }
}

$lobby = Game::lobby('host', 'Host');
Game::join($lobby, 'first', 'First');
Game::join($lobby, 'second', 'Second');
Game::leave($lobby, 'second');
check(!isset($lobby['players']['second']) && $lobby['host'] === 'host', 'Leaving must remove only the departing player.');
Game::leave($lobby, 'host');
check($lobby['host'] === 'first', 'The next player must become host when the host leaves.');
Game::leave($lobby, 'first');
check($lobby['host'] === null && $lobby['players'] === [], 'An empty lobby must have no host.');
Game::join($lobby, 'returning', 'Host');
check($lobby['host'] === 'returning', 'The first player to rejoin an empty room must become host.');
foreach (['nominate', 'vote', 'lord_discard', 'minister_enact', 'veto', 'executive', 'game_over'] as $phase) {
    $lobby['phase'] = $phase;
    rejects(function () use (&$lobby) { Game::leave($lobby, 'returning'); }, "Leaving during $phase must fail.");
    check(isset($lobby['players']['returning']) && $lobby['host'] === 'returning', 'A rejected leave must not change membership.');
}

$g = Game::lobby('p0', 'Player 0');
for ($count = 1; $count < 5; ++$count) {
    rejects(fn () => Game::start($g, 'p0'), "Starting with $count players must fail.");
    check($g['phase'] === 'lobby' && count(array_filter($g['players'], fn ($p) => $p['role'] !== null)) === 0, 'A rejected start must not assign roles.');
    if ($count < 4) Game::join($g, "p$count", "Player $count");
}
Game::join($g, 'p4', 'Player 4');
rejects(fn () => Game::start($g, 'p1'), 'Only the host may start the game.');
check($g['phase'] === 'lobby' && count(array_filter($g['players'], fn ($p) => $p['role'] !== null)) === 0, 'A non-host start must not assign roles.');

foreach ([
    5 => [3, 1, 6, 11], 6 => [4, 1, 6, 11], 7 => [4, 2, 6, 11],
    8 => [5, 2, 6, 11], 9 => [5, 3, 6, 11], 10 => [6, 3, 6, 11],
    11 => [6, 4, 7, 12], 12 => [7, 4, 7, 13], 13 => [7, 5, 8, 14],
    14 => [8, 5, 8, 15], 15 => [8, 6, 9, 17], 16 => [9, 6, 10, 18],
    17 => [9, 7, 10, 19], 18 => [10, 7, 11, 20], 19 => [10, 8, 11, 21],
    20 => [11, 8, 12, 22],
] as $count => [$peasants, $knights, $peasantPolicies, $knightPolicies]) {
    $g = Game::lobby('p0', 'Player 0');
    for ($i = 1; $i < $count; ++$i) Game::join($g, "p$i", "Player $i");
    foreach ($g['players'] as $actor => $_) {
        $view = Game::view($g, $actor);
        check($view['role'] === null, "Roles must not be assigned before starting with $count players.");
        foreach ($view['players'] as $visible) check(!isset($visible['role']) && !isset($visible['knownRole']), 'Lobby must not disclose roles.');
    }
    $shields = array_column($g['players'], 'heraldry', 'name');
    check(count(array_unique($shields)) === $count, 'Each player must have a distinct shield.');
    Game::start($g, 'p0');
    $roles = array_count_values(array_column($g['players'], 'role'));
    check(count($roles) === 3 && ($roles['king'] ?? 0) === 1 && ($roles['peasant'] ?? 0) === $peasants && ($roles['knight'] ?? 0) === $knights, "Incorrect role distribution for $count players.");
    foreach ($g['players'] as $actor => $_) {
        $view = Game::view($g, $actor);
        check($view['deckRemaining'] === $peasantPolicies + $knightPolicies && $view['burntCount'] === 0, 'The policy deck counts must be visible to every player.');
    }
    $policies = array_count_values($g['deck']);
    check(count($g['deck']) === $peasantPolicies + $knightPolicies && ($policies['peasant'] ?? 0) === $peasantPolicies && ($policies['knight'] ?? 0) === $knightPolicies, "Incorrect policy deck for $count players.");
    check(array_column($g['players'], 'heraldry', 'name') === $shields, 'Starting must preserve shields.');
    rejects(fn () => Game::start($g, 'p0'), 'A running game cannot be started again.');
    foreach ($g['players'] as $actor => $self) {
        $view = Game::view($g, $actor);
        check($view['role'] === $self['role'], "Each player must receive their own role for $count players.");
        foreach ($view['players'] as $visible) {
            $role = $g['players'][$visible['id']]['role'];
            $expected = $self['role'] === 'knight' && in_array($role, ['king', 'knight'], true) ? $role : null;
            check(($visible['knownRole'] ?? null) === $expected && !isset($visible['role']), "Incorrect role visibility for $count players.");
        }
    }
    $g['phase'] = 'game_over';
    foreach ($g['players'] as $actor => $_) {
        foreach (Game::view($g, $actor)['players'] as $visible) {
            check($visible['role'] === $g['players'][$visible['id']]['role'], 'Game over must reveal every role.');
        }
    }
    Game::act($g, 'p0', 'rematch');
    check(array_column($g['players'], 'heraldry', 'name') === $shields, 'A rematch must preserve shields.');
    check(count(array_filter($g['players'], fn ($p) => $p['role'] !== null)) === 0, 'A rematch must clear all roles in the lobby.');
    Game::start($g, 'p0');
    $roles = array_count_values(array_column($g['players'], 'role'));
    check(count($roles) === 3 && ($roles['king'] ?? 0) === 1 && ($roles['knight'] ?? 0) === $knights && ($roles['peasant'] ?? 0) === $peasants, "A rematch must redeal the correct roles for $count players.");
    $policies = array_count_values($g['deck']);
    check(($policies['peasant'] ?? 0) === $peasantPolicies && ($policies['knight'] ?? 0) === $knightPolicies, "A rematch must rebuild the policy deck for $count players.");
}

$full = Game::lobby('p0', 'Player 0');
for ($i = 1; $i < 20; ++$i) Game::join($full, "p$i", "Player $i");
rejects(fn () => Game::join($full, 'p20', 'Player 20'), 'A twenty-first player must not join.');
check(count($full['players']) === 20, 'A rejected join must not change the room size.');

$large = game(20);
$candidate = nominate($large);
vote($large, true);
check($large['phase'] === 'lord_discard' && count($large['hand']) === 3, 'A full room must be able to elect a government and draw policies.');
Game::act($large, $large['lord'], 'discard', ['index' => 0]);
Game::act($large, $candidate, 'enact', ['index' => 0]);
check($large['peasant'] + $large['knight'] === 1, 'A full room must be able to enact a policy.');

foreach ([
    5 => [null, null, 'peek', 'execute', 'execute'],
    6 => [null, null, 'peek', 'execute', 'execute'],
    7 => [null, 'investigate', 'special', 'execute', 'execute'],
    8 => [null, 'investigate', 'special', 'execute', 'execute'],
    9 => ['investigate', 'investigate', 'special', 'execute', 'execute'],
    10 => ['investigate', 'investigate', 'special', 'execute', 'execute'],
    11 => ['investigate', 'investigate', 'investigate', 'special', 'execute', 'execute'],
    20 => ['investigate', 'investigate', 'investigate', 'special', 'execute', 'execute'],
] as $count => $powers) {
    foreach ($powers as $index => $expected) {
        $g = game($count);
        $g['phase'] = 'minister_enact';
        $g['lord'] = 'p0';
        $g['minister'] = 'p1';
        $g['knight'] = $index;
        $g['hand'] = ['knight', 'peasant'];
        Game::act($g, 'p1', 'enact', ['index' => 0]);
        check($g['knight'] === $index + 1 && $g['power'] === $expected, "Incorrect executive power for $count players at Royalist policy " . ($index + 1) . '.');
        check($g['phase'] === ($expected === null ? 'nominate' : 'executive'), 'A Royalist power must be resolved before the next election.');
    }
}

foreach ([8, 9, 10, 11, 14, 15, 20] as $count) {
    foreach ([3, 4] as $policyNumber) {
        foreach ([false, true] as $chaos) {
            $g = game($count);
            foreach ($g['players'] as &$player) $player['role'] = 'peasant';
            unset($player);
            $g['players']['p2']['role'] = 'king';
            $g['players']['p3']['role'] = 'knight';
            $g['events'] = [];
            $g['lord'] = 'p0';
            $g['minister'] = 'p1';
            $g['peasant'] = $policyNumber - 1;
            if ($chaos) {
                $g['tracker'] = 2;
                $g['deck'][0] = 'peasant';
                $g['phase'] = 'vote';
                vote($g, false);
            } else {
                $g['phase'] = 'minister_enact';
                $g['hand'] = ['peasant', 'knight'];
                Game::act($g, 'p1', 'enact', ['index' => 0]);
            }
            $expected = !$chaos && $count >= 9 && ($policyNumber === 3 || ($count > 14 && $policyNumber === 4));
            check($g['phase'] === ($expected ? 'beheading' : 'nominate'), "Incorrect beheading trigger for $count players at Parliamentarian policy $policyNumber.");
            if (!$expected) continue;

            $before = Game::view($g, 'p4');
            check($before['phase'] === 'beheading' && !str_contains(json_encode($before['events']), 'Player 2'), 'The public beheading state must not name the King.');
            $alternative = $g;
            $alternative['players']['p2']['role'] = 'knight';
            $alternative['players']['p3']['role'] = 'king';
            check(Game::view($alternative, 'p4') === $before, 'The API view must not depend on which player is King.');
            rejects(fn () => Game::act($g, 'p4', 'behead', ['target' => 'p0']), 'Only the King may behead.');
            rejects(fn () => Game::act($g, 'p2', 'behead', ['target' => 'p2']), 'The King cannot behead themself.');
            rejects(fn () => Game::act($g, 'p2', 'behead', ['target' => 'missing']), 'The King must choose a living player.');
            $g['players']['p5']['alive'] = false;
            rejects(fn () => Game::act($g, 'p2', 'behead', ['target' => 'p5']), 'The King cannot behead an eliminated player.');
            $g['players']['p5']['alive'] = true;
            Game::act($g, 'p2', 'behead', ['target' => 'p0']);
            Game::act($alternative, 'p3', 'behead', ['target' => 'p0']);
            check(!$g['players']['p0']['alive'] && $g['phase'] === 'nominate' && $g['lord'] === 'p1', 'Beheading the Lord must advance to the next living Lord.');
            $after = Game::view($g, 'p4');
            check(Game::view($alternative, 'p4') === $after, 'The beheading result must not identify its actor in the API view.');
            check(end($after['events']) === 'Player 0 was secretly beheaded.', 'The chronicle must identify only the victim.');
            check(!str_contains(json_encode($after['events']), 'Player 2') && !isset($after['players'][2]['role']) && !isset($after['players'][2]['knownRole']), 'The API must not reveal the King through the beheading.');
            rejects(fn () => Game::act($g, 'p2', 'behead', ['target' => 'p1']), 'A beheading cannot be repeated.');
        }
    }
}

foreach ([10, 11] as $count) {
    $offset = $count > 10 ? 1 : 0;
    foreach ([false, true] as $eligible) {
        $g = game($count);
        foreach ($g['players'] as &$player) $player['role'] = 'peasant';
        unset($player);
        $candidate = nominate($g);
        $g['players'][$candidate]['role'] = 'king';
        $g['knight'] = 3 + $offset - ($eligible ? 0 : 1);
        vote($g, true);
        check($g['phase'] === ($eligible ? 'game_over' : 'lord_discard'), 'King election must use the player-count threshold.');
    }
    $g = game($count);
    $g['phase'] = 'minister_enact';
    $g['lord'] = 'p0';
    $g['minister'] = 'p1';
    $g['hand'] = ['knight', 'peasant'];
    $g['knight'] = 4 + $offset;
    rejects(fn () => Game::act($g, 'p1', 'request_veto'), 'Veto must not be available early.');
    ++$g['knight'];
    Game::act($g, 'p1', 'request_veto');
    check($g['phase'] === 'veto', 'Veto must become available at the correct threshold.');
    Game::act($g, 'p0', 'veto', ['yes' => false]);
    Game::act($g, 'p1', 'enact', ['index' => 0]);
    check($g['phase'] === 'game_over' && $g['winner'] === 'knight', 'Royalist policy victory must use the player-count threshold.');
}

$g = game(11);
$g['phase'] = 'minister_enact';
$g['lord'] = 'p0';
$g['minister'] = 'p1';
$g['knight'] = 5;
$g['hand'] = ['knight', 'peasant'];
Game::act($g, 'p1', 'enact', ['index' => 0]);
check($g['phase'] === 'executive' && $g['power'] === 'execute' && $g['winner'] === null, 'The sixth Royalist policy in a large game grants execution rather than victory.');

$g = game(15);
$g['phase'] = 'minister_enact';
$g['minister'] = 'p1';
$g['peasant'] = 4;
$g['hand'] = ['peasant', 'knight'];
Game::act($g, 'p1', 'enact', ['index' => 0]);
check($g['phase'] === 'game_over' && $g['winner'] === 'peasant', 'The fifth Parliamentarian policy wins without another beheading.');

$legacy = Game::lobby('p0', 'Player 0');
for ($i = 1; $i < 5; ++$i) Game::join($legacy, "p$i", "Player $i");
unset($legacy['players']['p1']['heraldry'], $legacy['players']['p3']['heraldry']);
$legacyShields = array_column(Game::view($legacy, 'p0')['players'], 'heraldry', 'name');
check(count(array_unique($legacyShields)) === 5, 'Legacy rooms must receive distinct shields.');
check($legacyShields === array_column(Game::view($legacy, 'p1')['players'], 'heraldry', 'name'), 'Legacy shields must be consistent across views.');
Game::start($legacy, 'p0');
check($legacyShields === array_column($legacy['players'], 'heraldry', 'name'), 'Legacy shields must persist when starting.');

$g = game();
foreach ($g['players'] as &$p) $p['role'] = 'peasant';
unset($p);
$g['players']['p0']['role'] = 'king';
$g['players']['p1']['role'] = 'knight';
check(!isset(Game::view($g, 'p0')['players'][1]['knownRole']), 'King must not know the knight in a five-player game.');
check((Game::view($g, 'p1')['players'][0]['knownRole'] ?? null) === 'king', 'Knight should know the King.');
check(!isset(Game::view($g, 'p2')['players'][0]['knownRole']), 'Peasants must not see other roles.');
$g7 = game(7);
foreach ($g7['players'] as &$p) $p['role'] = 'peasant';
unset($p);
$g7['players']['p0']['role'] = 'king';
$g7['players']['p1']['role'] = 'knight';
check(!isset(Game::view($g7, 'p0')['players'][1]['knownRole']), 'King must not know knights in larger games.');

$g = game();
$candidate = nominate($g);
$voters = array_keys($g['players']);
Game::act($g, $voters[0], 'vote', ['yes' => true]);
check(!isset(Game::view($g, $voters[1])['votes']), 'Unrevealed ballots must stay private.');
rejects(fn () => Game::act($g, $voters[0], 'vote', ['yes' => false]), 'A player must not vote twice.');
foreach (array_slice($voters, 1) as $id) Game::act($g, $id, 'vote', ['yes' => true]);
check($g['phase'] === 'lord_discard' && count($g['hand']) === 3, 'A passed election must begin legislation.');
check(Game::view($g, $candidate)['deckRemaining'] === 14 && Game::view($g, $candidate)['burntCount'] === 0, 'Drawing policies must update the visible deck count.');
check(!isset(Game::view($g, $candidate)['hand']), 'The Minister must not see the Lord’s hand.');
rejects(fn () => Game::act($g, $candidate, 'discard', ['index' => 0]), 'The Minister must not discard for the Lord.');
$lord = $g['lord'];
Game::act($g, $lord, 'discard', ['index' => 0]);
check(count(Game::view($g, $candidate)['hand']) === 2, 'The Minister must receive two policies.');
check(Game::view($g, $candidate)['deckRemaining'] === 14 && Game::view($g, $candidate)['burntCount'] === 1, 'Discarding a policy must update the visible burnt count.');
check(!isset(Game::view($g, $lord)['hand']), 'The Lord must not see the Minister’s remaining hand.');
rejects(fn () => Game::act($g, $lord, 'chat', ['text' => 'hello']), 'Chat must be disabled during legislation.');
Game::act($g, $candidate, 'enact', ['index' => 0]);
check($g['peasant'] + $g['knight'] === 1, 'Exactly one policy must be enacted.');
check(Game::view($g, $candidate)['deckRemaining'] === 14 && Game::view($g, $candidate)['burntCount'] === 2, 'Enacting a policy must update the visible burnt count.');

$g = game();
$g['deck'][0] = 'peasant';
for ($i = 0; $i < 3; ++$i) {
    nominate($g);
    vote($g, false);
}
check($g['peasant'] === 1 && $g['tracker'] === 0, 'Three failed elections must enact the top policy.');
check($g['lastLord'] === null && $g['lastMinister'] === null, 'Chaos must clear term limits.');

$g = game();
foreach ($g['players'] as &$p) $p['role'] = 'peasant';
unset($p);
$candidate = nominate($g);
$g['players'][$candidate]['role'] = 'king';
$g['knight'] = 3;
vote($g, true);
check($g['phase'] === 'game_over' && $g['winner'] === 'knight', 'Electing the King after three knight policies must end the game.');
check(isset(Game::view($g, 'p0')['players'][0]['role']), 'Roles should be revealed after the game.');

$g = game();
$g['phase'] = 'executive';
$g['power'] = 'investigate';
$lord = $g['lord'];
$target = current(array_values(array_diff(array_keys($g['players']), [$lord])));
$g['players'][$target]['role'] = 'king';
Game::act($g, $lord, 'power', ['target' => $target]);
check(str_contains(end($g['players'][$lord]['private']), 'Royalist loyalty'), 'Investigation must reveal team, not the King role.');
check(count(Game::view($g, $target)['private']) === 0, 'Investigation results must remain private.');

$g = game();
$g['phase'] = 'executive';
$g['power'] = 'special';
$lord = $g['lord'];
$ids = array_keys($g['players']);
$next = $ids[(array_search($lord, $ids, true) + 1) % count($ids)];
Game::act($g, $lord, 'power', ['target' => $next]);
nominate($g);
vote($g, false);
check($g['lord'] === $next, 'The player after the calling Lord must still receive their ordinary turn.');

$g = game();
$g['phase'] = 'minister_enact';
$g['lord'] = 'p0';
$g['minister'] = 'p1';
$g['knight'] = 5;
$g['hand'] = ['knight', 'peasant'];
Game::act($g, 'p1', 'request_veto');
Game::act($g, 'p0', 'veto', ['yes' => false]);
rejects(fn () => Game::act($g, 'p1', 'request_veto'), 'A refused veto cannot be requested again.');
Game::act($g, 'p1', 'enact', ['index' => 1]);
check($g['peasant'] === 1, 'The Minister must enact a policy after a refused veto.');

for ($trial = 0; $trial < 100; ++$trial) {
    $g = game(random_int(5, 20));
    $totalPolicies = count($g['deck']);
    for ($step = 0; $step < 500 && $g['phase'] !== 'game_over'; ++$step) {
        switch ($g['phase']) {
            case 'nominate':
                nominate($g);
                break;
            case 'vote':
                vote($g, random_int(0, 3) !== 0);
                break;
            case 'lord_discard':
                Game::act($g, $g['lord'], 'discard', ['index' => random_int(0, 2)]);
                break;
            case 'minister_enact':
                Game::act($g, $g['minister'], 'enact', ['index' => random_int(0, 1)]);
                break;
            case 'executive':
                $targets = array_keys(array_filter($g['players'], fn ($p, $id) => $p['alive'] && $id !== $g['lord'] && ($g['power'] !== 'investigate' || !$p['investigated']), ARRAY_FILTER_USE_BOTH));
                $data = $g['power'] === 'peek' ? [] : ['target' => $targets[array_rand($targets)]];
                Game::act($g, $g['lord'], 'power', $data);
                break;
            case 'beheading':
                $king = null;
                foreach ($g['players'] as $id => $player) {
                    if ($player['role'] === 'king') $king = $id;
                }
                $targets = array_keys(array_filter($g['players'], fn ($p, $id) => $p['alive'] && $id !== $king, ARRAY_FILTER_USE_BOTH));
                Game::act($g, $king, 'behead', ['target' => $targets[array_rand($targets)]]);
                break;
            default:
                throw new RuntimeException('Unexpected phase: ' . $g['phase']);
        }
        check(count($g['deck']) + count($g['discard']) + count($g['hand']) + $g['peasant'] + $g['knight'] === $totalPolicies, 'Policies must be conserved throughout the game.');
    }
    check($g['phase'] === 'game_over', 'A simulated game did not finish.');
}

echo "Game tests passed.\n";
