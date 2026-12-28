<?php

declare(strict_types=1);

namespace SecretKnights;

final class RoomCode
{
    private const ADJECTIVES = [
        'ancient', 'armored', 'ashen', 'azure', 'battle', 'blessed', 'bold', 'brave',
        'bright', 'bronze', 'courtly', 'chivalrous', 'cinder', 'chivalric', 'crusading', 'cobalt',
        'courageous', 'crimson', 'crowned', 'daring', 'dark', 'dawnlit', 'diamond', 'dragon',
        'dusky', 'fabled', 'feudal', 'emerald', 'enduring', 'faithful', 'fearless', 'fortified',
        'fierce', 'flaming', 'gallant', 'gilded', 'glorious', 'golden', 'granite', 'gray',
        'great', 'garnet', 'grim', 'hallowed', 'honorable', 'hidden', 'honored', 'iron',
        'jade', 'just', 'keen', 'kind', 'knightly', 'loyal', 'lunar', 'mighty',
        'moonlit', 'noble', 'oaken', 'lordly', 'opal', 'ornate', 'patient',
        'peaceful', 'peerless', 'plucky', 'polished', 'proud', 'questing', 'radiant', 'righteous',
        'runeclad', 'regal', 'revered', 'royal', 'ruby', 'rune', 'sacred', 'scarlet',
        'secret', 'shining', 'silent', 'silver', 'skyward', 'stately', 'steady', 'stern',
        'stone', 'strong', 'sunlit', 'swift', 'tempered', 'thunder', 'timeless', 'tireless',
        'towering', 'valiant', 'verdant', 'vigilant', 'violet', 'virtuous', 'venerable', 'warded',
        'watchful', 'weathered', 'white', 'wary', 'wise', 'worthy', 'valiant', 'zealous',
        'armorial', 'battered', 'blazing', 'boundless', 'swordbound', 'celestial', 'charmed', 'steadfast',
        'dread', 'lancebound', 'enchanted', 'legendary', 'frosted', 'mounted', 'swordwise', 'pious',
    ];

    private const NOUNS = [
        'abbey', 'aegis', 'armory', 'anchor', 'anvil', 'armorer', 'archer', 'arrow',
        'banner', 'baron', 'bastion', 'battle', 'beacon', 'bell', 'bishop', 'blade',
        'blazon', 'bloom', 'boar', 'bolt', 'bow', 'bridge', 'buckler', 'castle',
        'chalice', 'champion', 'chapel', 'chariot', 'citadel', 'claymore', 'cloister', 'coronation',
        'crossbow', 'coronet', 'council', 'courage', 'court', 'crusader', 'crystal', 'dagger',
        'dawn', 'decree', 'defender', 'dragon', 'duchess', 'duke', 'eagle', 'armour',
        'emerald', 'empire', 'falcon', 'fletcher', 'fiefdom', 'barony', 'flag', 'flame',
        'fortress', 'fountain', 'galahad', 'garrison', 'gauntlet', 'glory', 'goblet', 'guardian',
        'halberd', 'hammer', 'harbor', 'hearth', 'helm', 'herald', 'heraldry', 'highness',
        'honor', 'horse', 'javelin', 'jewel', 'journey', 'justice', 'keeper', 'king',
        'kingdom', 'knight', 'lance', 'legend', 'lion', 'lute', 'majesty', 'marshal',
        'battlement', 'barding', 'mercy', 'minster', 'monarch', 'moon', 'motto', 'mount',
        'oath', 'chivalry', 'orchard', 'page', 'paladin', 'pageant', 'parchment', 'peace',
        'peasant', 'pendant', 'phoenix', 'pike', 'pilgrim', 'plume', 'prince', 'princess',
        'quest', 'quiver', 'rampart', 'raven', 'realm', 'regent', 'relic', 'retinue',
        'livery', 'saber', 'scepter', 'sentry', 'shield', 'squire', 'standard', 'siege',
        'steward', 'stirrup', 'vassal', 'sword', 'throne', 'tournament', 'tower', 'treasure',
    ];

    public static function generate(): string
    {
        return self::ADJECTIVES[random_int(0, count(self::ADJECTIVES) - 1)]
            . '-'
            . self::NOUNS[random_int(0, count(self::NOUNS) - 1)];
    }

    public static function isValid(string $code): bool
    {
        return preg_match('/^(?:[a-f0-9]{32}|[a-z]{3,12}-[a-z]{3,12})$/D', $code) === 1;
    }
}
