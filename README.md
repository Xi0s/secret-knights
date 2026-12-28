# Secret Knights

A noncommercial, medieval-themed multiplayer adaptation of *Secret Hitler* for 5–20 players. Players are secretly Parliamentarians, knights, or the King; the knights and King are royalists. Lord and Minister replace the original government titles. React/TypeScript provides the interface, Symfony/PHP owns the game rules, MariaDB persists rooms, and a PHP WebSocket service sends player-specific updates. Optional voice uses WebRTC through a self-hosted TURN relay.

Players can leave a room while it is in the lobby and rejoin using its invitation link. If the host leaves, the next player becomes host; an empty room remains available until its normal expiry. Leaving is unavailable once a game starts, until the host returns the court to the lobby.

## Deploy PHP on Linux without containers

### Worker-free shared-hosting build

Run **`npm ci && npm run build:polling`** locally with PHP 8.3+, Composer, and Node.js 22+ installed. This single build path sets `APP_TRANSPORT=polling` automatically for the frontend and packaged backend configuration, and produces:

- `dist/secret-knights-polling-frontend.tar.gz`: compiled frontend and matching root `.htaccess`.
- `dist/secret-knights-polling-backend.tar.gz`: private PHP application/dependencies/configuration template, public `/api/` entry point, and matching root `.htaccess`.
- `dist/secret-knights-shared.tar.gz`: both together for one upload.

Use the combined archive, or extract both separate archives into the same staging directory before arranging the files on the server. `npm run build:shared` is an alias of this same build path. No Node.js, Composer, Docker, WebSocket worker, reverse proxy, or TURN server is required on the hosting account.

Packaging excludes macOS metadata (`._*`, `.DS_Store`, and `__MACOSX`). Keep the real `.htaccess` and `.env.example` files; they are required. If a Mac extraction/upload tool creates new `._*` files afterward, exclude those from the upload too.

The repository tracks the standalone root rewrite template at `deploy/public/.htaccess` and the API rewrite file at `deploy/api/.htaccess`. The polling build emits the standalone rules into `dist/.htaccess`; every backend/combined archive includes both `public/.htaccess` and `public/api/.htaccess`. Dotfiles are hidden by default in many file browsers: enable **Show Hidden Files (dotfiles)** in cPanel File Manager and include them when uploading. Copying with `cp -R public/. /path/to/public_html/` includes dotfiles; `public/*` does not. The Docker build keeps its separate root `index.php` layout.

Extract outside the web root, place `app/` at `/home/account/app/`, and copy **all** contents of `public/`, including both `.htaccess` files, into `/home/account/public_html/`. Use the cPanel database/PHP setup below. Copy `app/.env.example` to `app/.env`, configure the database, origin and two distinct random secrets (`APP_SECRET` and `DATABASE_PASSWORD`), and keep `APP_TRANSPORT=polling`. Do not replace the bundled frontend with the ordinary WebSocket build. Subfolder builds use, for example, `APP_BASE_PATH=/games/knights/ npm run build:polling`; set the same path in the server's `.env` and adjust the private `$appDirectory` when the API is in a physical subfolder.

Gameplay, text chat, host removal, and seat transfers use authenticated HTTP requests. Each browser requests player-specific state every two seconds after the previous request finishes, with backoff on failures; polling does not extend the room's 24-hour inactivity deadline. Actions are not automatically retried after a network failure, because they may already have completed. Updates are less immediate than WebSockets and multiple tabs can share a seat. **Built-in voice is disabled** in this build, including the TURN credentials endpoint.

In cPanel **Cron Jobs**, optionally schedule `php /home/account/app/backend/bin/cleanup.php` hourly using your provider's PHP 8.3+ CLI path. This short-lived command deletes expired rooms, rate-limit entries, and transfer links; it is not a persistent worker. Room/session expiry is enforced on requests even without the cron job, but stale rows otherwise accumulate. Keep the job's error reporting enabled.

The ordinary `npm run build` / PHP-only bundle below retains WebSocket support and its existing voice behavior.

#### Test polling with Docker Compose

Copy `.env.example` to `.env` and set valid, distinct `APP_SECRET`, `DATABASE_PASSWORD`, and `MYSQL_ROOT_PASSWORD` values. Run `docker compose -p secret-knights-polling -f docker-compose-polling.yml up -d --build`. This **standalone** secondary Compose file uses the same database/app setup, forces `APP_TRANSPORT=polling` at frontend build time and PHP runtime, and starts only `db` and `app`; do not combine it with `compose.yaml` using multiple `-f` arguments. TURN values are unused and may be omitted.

Use the existing HTTPS reverse proxy setup for `127.0.0.1:8080`, without the `/socket` location. For local testing only, set `APP_ORIGIN=http://localhost:8080` and visit that origin directly. Keep `APP_BASE_PATH` consistent with the build/runtime. The distinct project name isolates the test database volume; stop the ordinary stack first if it is already using port 8080. Stop testing with `docker compose -p secret-knights-polling -f docker-compose-polling.yml down`; the database volume is retained.

### PHP-only bundle with a WebSocket worker

Run `bash deploy/package-php.sh` on a machine with PHP 8.3+ and Composer. This creates `dist/secret-knights-php.tar.gz` with production Composer dependencies and an Apache front controller in `public/api/`; no Docker or Node.js is needed to package the backend. You can pass an output archive path as the first argument. The bundle excludes local secrets, tests, frontend files, and runtime caches.

1. Upload the archive, for example with `scp dist/secret-knights-php.tar.gz deploy@server:/tmp/`, and extract it into `/srv/secret-knights`: `sudo mkdir -p /srv/secret-knights && sudo tar -xzf /tmp/secret-knights-php.tar.gz -C /srv/secret-knights`. Keep `app/` **outside the web root**; expose only `public/`. The resulting layout is `app/backend/`, `app/vendor/`, and `public/api/index.php`.
2. Install PHP 8.3+ with `pdo_mysql`, `mbstring`, and CLI `pcntl`/`posix`, Apache with a PHP handler (PHP-FPM or mod_php), and MariaDB on the server. Create a database and a dedicated database user, then import `app/backend/schema.sql` into the empty database. Imports are initial setup, not an update/migration command.
3. Copy `app/.env.example` to `app/.env`. Set `DATABASE_URL=mysql:host=127.0.0.1;dbname=secret_knights;charset=utf8mb4` (or your database host), `DATABASE_USER`, `DATABASE_PASSWORD`, `APP_ORIGIN`, `APP_SECRET`, `TURN_HOST`, and `TURN_SECRET`. Use distinct randomly generated secrets as described below. Keep `APP_BASE_PATH=/` when the frontend is at `/` and the API is at `/api/`; **do not set it to `/api/`**. Restrict `.env` to the deployment owner and PHP service group, for example mode `0640`. Make only `app/var/` writable by the PHP service user: `sudo chown -R www-data:www-data /srv/secret-knights/app/var`.
4. Enable Apache `mod_rewrite` and configure your HTTPS virtual host with the following mapping. Configure the PHP handler, certificates, and security headers as appropriate for your server; `.htaccess` alone does not enable PHP execution. Do not expose PHP source files through a static-only web server.

   ```apache
   Alias "/api/" "/srv/secret-knights/public/api/"
   <Directory "/srv/secret-knights/public/api">
       Require all granted
       AllowOverride FileInfo Options Indexes
       Options -Indexes -MultiViews
   </Directory>
   ```

   Restart/reload Apache after configuring it. Requests such as `/api/rooms` are rewritten to `public/api/index.php`, keeping the existing API routes. Upload the frontend separately to the same HTTPS origin using `npm ci && npm run build`; copy `dist/` contents to your document root, but use the PHP bundle's `public/.htaccess` instead of the frontend build's `.htaccess`. The bundle's root rewrite rule sends API requests to `api/index.php` rather than the Docker entry point. The API bundle does not include the frontend. Exclude `/api/` from any other frontend/proxy catch-all routing.
5. Multiplayer also needs the native WebSocket process. Copy `secret-knights-socket.service` to `/etc/systemd/system/`, adjust its PHP binary, service user, and paths if needed, then run `sudo systemctl daemon-reload && sudo systemctl enable --now secret-knights-socket`. Proxy `/socket` to `127.0.0.1:8081` with WebSocket upgrades and the original `Origin` header as in the nginx example below (or use Apache `mod_proxy`/`mod_proxy_http`). The process binds port 8081 on all interfaces, so block external access to that port with the host firewall. Install/configure native coturn with `docker/turnserver.conf` and the TURN settings below if voice is required; the API still requires valid TURN configuration even when voice is unused.

For subfolder hosting, set the same `APP_BASE_PATH`, such as `/games/knights/`, on the frontend build and in `app/.env`, map `/games/knights/api/` to `public/api/`, and proxy `/games/knights/socket`. The API entry point preserves the `/api/` route segment under either layout.

For updates, back up `app/.env` and the database, enable maintenance mode at your web server, replace the bundle's files, clear the generated contents of `app/var/cache/` if present, restore ownership of `app/var/`, and restart the WebSocket service and PHP-FPM (or Apache with mod_php) before ending maintenance mode. Extraction does not remove obsolete files; remove retired application files deliberately or deploy into a fresh release directory while retaining the server-only `.env`. Never copy the private `app/` directory into `/api/` or publish `.env`, `vendor/`, or the SQL schema.

### cPanel / shared hosting

The PHP bundle supports Apache-compatible cPanel hosting; you do not need root access, Docker, Composer, or Node.js **on the hosting account**. Build the archive and frontend locally, then upload through File Manager, SFTP, or FTP. Enable PHP 8.3+ for the domain in **MultiPHP Manager** or the provider's PHP selector, with `pdo_mysql` and `mbstring`. Confirm that `.htaccess` rewriting is supported and keep any cPanel-generated PHP handler directives when merging `.htaccess` files.

For a typical account, extract the archive outside `public_html` and arrange the files as follows:

```text
/home/account/app/                 # private backend, vendor, .env and var
/home/account/public_html/api/     # bundle's public/api contents, including .htaccess
/home/account/public_html/         # frontend dist contents and bundle's public/.htaccess
```

Do not upload the entire archive into `public_html`. Show hidden files in File Manager so both `.htaccess` files and `.env.example` are visible. The default API bootstrap automatically finds the private `app/` sibling of `public_html`. For addon domains with a different document root, or a physical subfolder such as `public_html/games/knights/api/`, edit `$appDirectory` in `api/index.php` to the absolute private path, e.g. `'/home/account/app'`. Keep that directory outside **every** domain's document root. For subfolder frontends, change `RewriteBase /` in the bundle's root `.htaccess` to the matching `APP_BASE_PATH`.

Create the database and user in **MySQL Database Wizard**, grant privileges to that database, and import `app/backend/schema.sql` through **phpMyAdmin**. cPanel often prefixes database and user names with the account name; use those complete names in `app/.env` and the database host supplied by your provider (often `localhost`). Set the origin and secrets as above. Make `app/var/` writable by the account's PHP process; use ownership and restrictive permissions, **not `0777`**. Preserve the generated PHP handler and unrelated domain rules when merging the bundle's root `.htaccess`, and ensure its `api/index.php` rule precedes existing SPA catch-all rules.

**WebSocket-build limitation:** The ordinary PHP-only bundle still requires a persistent WebSocket worker and same-origin `/socket` proxy for multiplayer. Many shared hosts prohibit these; use `npm run build:shared` instead. The supplied systemd unit is only for administrator-managed Linux servers. Voice in the WebSocket build additionally requires a reachable TURN server.

## Run on a Linux server with Docker

You need Docker Engine with Docker Compose, a public domain, a public IP address, and an HTTPS reverse proxy with certificates you manage.

1. Copy `.env.example` to `.env`. Set `APP_ORIGIN` to the exact public HTTPS origin, with no trailing slash; set `TURN_HOST` to a hostname resolving to the public IP, `TURN_REALM` to your domain, and `TURN_EXTERNAL_IP` to the public IP. Set three different randomly generated values for `APP_SECRET`, `TURN_SECRET`, and `DATABASE_PASSWORD`, and a separate `MYSQL_ROOT_PASSWORD`. For example, generate each with `openssl rand -hex 32`. Never publish `.env`.
2. Run `docker compose up -d --build`. MariaDB initializes its schema only on the first startup of a new database volume.
3. Configure your reverse proxy to terminate TLS and route ordinary traffic to `127.0.0.1:8080` and `/socket` WebSocket upgrades to `127.0.0.1:8081`. Preserve the browser's `Origin` header; it must match `APP_ORIGIN`. An nginx example follows.
4. Open TCP and UDP port 3478 and UDP ports 49160–50159 to the TURN host. The TURN container uses host networking and therefore requires Linux. If the server is behind NAT, configure coturn's external/public-to-private IP mapping as appropriate for your network. Make sure TURN can communicate with its own public relay addresses. `docker/turnserver.conf` blocks private, loopback, link-local, shared, reserved, multicast, documentation, and IPv6 transition destinations. TCP peer relaying is disabled; TURN over TCP still carries WebRTC UDP traffic. These restrictions intentionally do not support LAN-only voice. Also enforce relay egress restrictions with the host firewall, including any internal services using publicly routable addresses; an address denylist cannot identify those services.
5. Visit the HTTPS origin, create a room, and share its invitation link. The host can start with 5–20 players.

## Hosting in a subfolder

Set `APP_BASE_PATH=/games/knights/` in `.env` on both the frontend build and the PHP/WebSocket services. It must start and end with `/`; the default `/` preserves root hosting. Keep `APP_ORIGIN=https://game.example.com` as the origin only, without the subfolder. Rebuild after changing the base path: `docker compose up -d --build` or `APP_BASE_PATH=/games/knights/ npm run build`.

Vite prefixes assets, API requests, WebSocket connections, room invitations, and seat-transfer links with this path. The Docker Apache configuration mounts the application at it. Configure the reverse proxy to preserve the entire URI: use `location = /games/knights/socket` for the WebSocket service and `location /games/knights/` for HTTP, retaining the example's `proxy_pass` targets **without a trailing slash**. Do not strip the subfolder before forwarding.

The frontend `dist/` includes `.htaccess`. Copy all build contents, including that hidden file, into `backend/public/`. For a separate Apache installation, enable `mod_rewrite`, allow `.htaccess` with `AllowOverride FileInfo Options Indexes`, and map the public directory using, for example, `Alias "/games/knights/" "/srv/secret-knights/backend/public/"`. The rewrite rules preserve existing assets, send `api/` requests to the PHP front controller, and route other application URLs to `index.html`. Missing assets and non-upgraded WebSocket requests return 404 rather than HTML. The PHP backend and WebSocket reverse proxy are still required; a static-only upload does not provide multiplayer.

Session cookies retain their existing secure, HttpOnly, SameSite-strict settings and root path, as required by the `__Host-` cookie prefix.

Root-hosting nginx example (change the locations as described above for subfolder hosting):

```nginx
map $http_upgrade $connection_upgrade {
    default upgrade;
    '' close;
}

server {
    listen 443 ssl;
    server_name game.example.com;
    ssl_certificate /path/to/fullchain.pem;
    ssl_certificate_key /path/to/private-key.pem;
    access_log off;

    location = /socket {
        proxy_pass http://127.0.0.1:8081;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_read_timeout 3600s;
    }

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
    }
}
```

Set up the port 80 to HTTPS redirect separately. Apply connection, request-size, and per-client rate limits at the reverse proxy; the application's IP-based limits see the proxy address unless trusted-proxy handling is explicitly configured. Avoid logging room invitation URLs or cookies. Do not expose the database, HTTP app, or WebSocket service directly to the internet. Manage TLS, firewall rules, updates, and monitoring on the host. No automated backups are configured.

## Playing

The host shares a room link and starts the game when everyone has joined. Each player receives a distinct heraldic shield unrelated to their secret role. Knights can see the other knights and the King, while the King cannot identify the knights, even in a 5–6 player game. Parliamentarians see no other roles. All roles are revealed at the end.

The Lord nominates a Minister, living players vote, and an elected government handles policies privately. A rejected election advances the tracker; three rejections enact the top policy. Royalist policies enacted by a government may grant executive powers. Parliamentarians win with five Parliamentarian policies or by executing the King. With 5–10 players, the veto becomes available after the fifth Royalist policy, and Royalists win with six Royalist policies or by electing the King as Minister after three. With 11–20 players, those thresholds are six, seven, and four respectively.

There is one King and one knight for every two players above three, rounded down. Games with 5–10 players use the standard deck of six Parliamentarian and eleven Royalist policies. For 11–20 players, multiply each count by the player count divided by ten and round to the nearest whole card. Games with 11–20 players add an investigation at the start of the 9–10 player Royalist power track. With 9–14 players, the third Parliamentarian policy lets the King secretly behead another living player; with 15–20, the third and fourth each do so. Policies enacted by failed elections count on the track but do not trigger beheadings. The victim is announced without identifying the King or revealing the victim's role. In larger rooms, scroll the player rows horizontally to see every seat.

Select **Rules** on the welcome screen or at the table for role counts, elections, legislation, and player-count-specific executive powers.

The host can remove players only in the lobby. During play, the game waits when a disconnected player's action is required. The host can generate a one-use, 15-minute seat transfer link, including for disconnected players. Using it invalidates that seat's previous session. **A host can transfer any seat without the player's consent and can therefore learn its role**; only play with a trusted host. Keep room and transfer links private. A room, its sessions and chat expire after 24 hours without a game action or chat message. Voice joins and WebSocket heartbeats do not extend that deadline.

Guest identities do not prevent someone with an invitation from joining multiple seats. The game relies on participants and the host to avoid impersonation and collusion. Server and database administrators can access hidden game state.

Voice is optional. Microphone permission is requested only after choosing to join, and the microphone starts muted. Voice is disconnected during legislation; rejoin afterward. Eliminated players can listen but cannot send text or speak in the normal client. Audio is not recorded by the application. The browser requests relay-only ICE candidates, but peer-to-peer voice cannot enforce muting or prevent modified clients from communicating on existing connections. TURN hides normal clients' IP addresses from their peers, not from the TURN operator, and a modified client can bypass client-side restrictions. Voice depends on microphone permissions, working TURN networking, sufficient relay ports and browser autoplay behavior.

## Development

Install PHP 8.3+, Composer, Node.js 22+, and a MariaDB instance. Configure environment variables as in `.env.example`, initialize `backend/schema.sql`, run the Symfony entry point behind a server, and run `php backend/bin/socket.php start`. `npm install` and `npm run dev` start Vite with proxies for the PHP service on port 8080 and WebSocket service on port 8081. For localhost development only, `APP_ORIGIN=http://localhost:5173` is supported; non-local origins require HTTPS.

Run `php backend/tests/game.php` for the game engine checks, `php backend/tests/room_code.php` for room-code checks, `php backend/tests/store.php` against an initialized test database for storage checks, and `npm run build` for the frontend type-check and production bundle.

Run `node --experimental-strip-types --test frontend/policyTracks.test.mjs` with Node.js 22.6+ for the policy track display checks.

Run `php backend/tests/config.php` for root/subfolder configuration and Apache API path handling checks.

Run `php backend/tests/polling.php` against an initialized test database with `APP_TRANSPORT=polling` for HTTP gameplay, chat, privacy, revocation, and inactivity checks.

After extracting a PHP deployment bundle, run `php backend/tests/deployment.php /path/to/extracted-bundle` to check its private/public layout and root/subfolder front-controller routing without a database. Pass `public_html` as a second argument after arranging the bundle in a cPanel-style layout.

The storage tests include SQL-injection payloads and verify native prepared statements. To verify a test TURN server using the supplied configuration, run `TURN_SECRET=<test-server-secret> python3 backend/tests/turn.py --host <test-server-ip> --port 3478`. The server must support IPv4 and IPv6 allocations. This checks authenticated permission denial for non-public addresses and acceptance for public peers without sending traffic to those peers.

## Attribution and license

Based on [Secret Hitler](https://www.secrethitler.com/), created by Mike Boxleiter, Tommy Maranges, and Mac Schubert. This adaptation replaces the original historical setting and terminology with a medieval King, royalist knights, and Parliamentarians, changes the King's knowledge in 5–6 player games, and implements online multiplayer and voice. It is shared under [Creative Commons Attribution-NonCommercial-ShareAlike 4.0 International](https://creativecommons.org/licenses/by-nc-sa/4.0/). The original license requires attribution, noncommercial use, and share-alike distribution.
