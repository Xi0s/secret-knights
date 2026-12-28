#!/usr/bin/env bash
set -euo pipefail

# macOS copyfile metadata otherwise creates AppleDouble (._*) archive entries.
export COPYFILE_DISABLE=1

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
shared=false
name=secret-knights-php
if [[ "${1:-}" == "--shared" ]]; then
    shared=true
    name=secret-knights-shared
    shift
    if [[ ! -f "$root/dist/index.html" || ! -f "$root/dist/.htaccess" || ! -f "$root/dist/.transport" ]] \
        || [[ "$(cat "$root/dist/.transport" 2>/dev/null)" != polling ]]; then
        printf 'Run npm run build:polling to build the polling frontend before packaging.\n' >&2
        exit 1
    fi
fi
output="${1:-$root/dist/$name.tar.gz}"
mkdir -p -- "$(dirname -- "$output")"
output="$(cd -- "$(dirname -- "$output")" && pwd)/$(basename -- "$output")"
stage="$(mktemp -d)"
trap 'rm -rf -- "$stage"' EXIT

mkdir -p "$stage/app/backend/public" "$stage/public/api"
cp "$root/composer.json" "$root/composer.lock" "$stage/app/"
cp -R "$root/backend/src" "$stage/app/backend/"
mkdir -p "$stage/app/backend/bin"
cp "$root/backend/bin/cleanup.php" "$stage/app/backend/bin/"
if ! $shared; then
    cp "$root/backend/bin/socket.php" "$stage/app/backend/bin/"
fi
cp "$root/backend/public/index.php" "$stage/app/backend/public/"
cp "$root/backend/schema.sql" "$stage/app/backend/"
cp "$root/.env.example" "$stage/app/.env.example"
if $shared; then
    sed -e 's/^APP_TRANSPORT=.*/APP_TRANSPORT=polling/' \
        -e 's/host=db;/host=localhost;/' -e '/^TURN_/d' -e '/^MYSQL_ROOT_PASSWORD=/d' \
        "$root/.env.example" > "$stage/app/.env.example"
    cp "$root/dist/index.html" "$stage/public/"
    cp -R "$root/dist/assets" "$stage/public/"
fi
cp "$root/deploy/api/index.php" "$root/deploy/api/.htaccess" "$stage/public/api/"
rewrite="$root/deploy/public/.htaccess"
if $shared; then rewrite="$root/dist/.htaccess"; fi
cp "$rewrite" "$stage/public/.htaccess"
if ! $shared; then cp "$root/deploy/secret-knights-socket.service" "$stage/"; fi
cp "$root/LICENSE" "$stage/"

composer install --working-dir="$stage/app" --no-dev --prefer-dist \
    --no-interaction --no-progress --no-scripts --optimize-autoloader
mkdir -p "$stage/app/var"
tar --exclude='._*' --exclude='.DS_Store' --exclude='__MACOSX' \
    -czf "$output" -C "$stage" .
printf 'PHP deployment bundle: %s\n' "$output"
if $shared; then
    directory="$(dirname -- "$output")"
    tar --exclude='._*' --exclude='.DS_Store' --exclude='__MACOSX' \
        -czf "$directory/secret-knights-polling-frontend.tar.gz" -C "$stage" \
        public/index.html public/assets public/.htaccess LICENSE
    tar --exclude='._*' --exclude='.DS_Store' --exclude='__MACOSX' \
        -czf "$directory/secret-knights-polling-backend.tar.gz" -C "$stage" \
        app public/api public/.htaccess LICENSE
    printf 'Frontend: %s\nBackend: %s\n' \
        "$directory/secret-knights-polling-frontend.tar.gz" \
        "$directory/secret-knights-polling-backend.tar.gz"
fi
