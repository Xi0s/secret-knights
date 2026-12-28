<?php

declare(strict_types=1);

namespace SecretKnights;

use RuntimeException;

final class Config
{
    public static function basePath(): string
    {
        $path = getenv('APP_BASE_PATH') ?: '/';
        if (!preg_match('~^/(?:[A-Za-z0-9_-]+/)*$~D', $path)) {
            throw new RuntimeException('APP_BASE_PATH must start and end with / and contain only letters, digits, underscores and hyphens in its segments.');
        }
        return $path;
    }

    public static function cookieName(): string
    {
        return str_starts_with((string) getenv('APP_ORIGIN'), 'https://') ? '__Host-sk_session' : 'sk_session';
    }

    public static function validate(): void
    {
        self::basePath();
        $origin = (string) getenv('APP_ORIGIN');
        $parts = parse_url($origin);
        $host = $parts['host'] ?? '';
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if (!$parts || !isset($parts['scheme'], $parts['host'])
            || (isset($parts['path']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']))
            || !($parts['scheme'] === 'https' || ($local && $parts['scheme'] === 'http'))) {
            throw new RuntimeException('APP_ORIGIN must be an HTTPS origin (HTTP is allowed only on localhost).');
        }
        foreach (['APP_SECRET', 'TURN_SECRET'] as $name) {
            $value = (string) getenv($name);
            if (strlen($value) < 32 || str_contains($value, 'replace-with')) {
                throw new RuntimeException("$name must be a unique, random secret of at least 32 characters.");
            }
        }
        $password = (string) getenv('DATABASE_PASSWORD');
        if (strlen($password) < 16 || str_contains($password, 'replace-with')) {
            throw new RuntimeException('DATABASE_PASSWORD must be a strong password of at least 16 characters.');
        }
        if (count(array_unique([(string) getenv('APP_SECRET'), (string) getenv('TURN_SECRET'), $password])) !== 3) {
            throw new RuntimeException('APP_SECRET, TURN_SECRET and DATABASE_PASSWORD must be different.');
        }
        if (!getenv('DATABASE_URL') || !getenv('DATABASE_USER') || !getenv('TURN_HOST')) {
            throw new RuntimeException('DATABASE_URL, DATABASE_USER and TURN_HOST are required.');
        }
    }
}
