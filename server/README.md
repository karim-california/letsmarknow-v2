# LetsMarkNow server (Laravel API + old web UI)

One Laravel app serving the backend API and the old `src/web` web UI
together, built for cPanel shared hosting: one subdomain, document root
`letsmarknow/public`, PHP 8.2+, and a single cron job. Visitors see the
old web UI (the `src/web` SPA, built into `public/webapp/` at deploy
time) at `/web/*`; `/` redirects there. The Inertia pages are no longer
routed and are not built for deploy. The deploy zip is fully automated:
one command builds it, and after extract + document root the site just
works (SQLite database auto-created, migrations auto-run). No MySQL
creation, no manual `.env` editing, no Terminal. Node is needed only at
build time on your own machine, never on cPanel. There is no
long-running worker.

> **Status: not live yet.** Nothing has been deployed to cPanel yet.
> The deploy zip unzips into ONE folder, `letsmarknow/`, holding the
> complete app; pending migrations run automatically on first request.
> The planned
> production address is `https://letsmarknow.riseup-asia.co`.
> The old Fastify `../backend` is untouched and stays until this reaches
> parity and is proven live.

Stack: Laravel 13, PHP 8.2+ (developed on 8.3), the old React `src/web`
SPA served from `public/webapp/` under `/web/*` (talking to the
same-origin `/api/v1`), Sanctum bearer tokens for the Chrome extension
and the web UI, SQLite everywhere by default (MySQL is an optional
override, see below). The former Inertia pages remain in the repo but
are no longer routed; deploy does not run the server npm build and does
not ship `public/build`.

Data hierarchy: Organization > Space > Collection > Group > Item, plus tags.

## Local development

```sh
cd server
composer install
cp .env.example .env          # Windows PowerShell: Copy-Item .env.example .env
php artisan key:generate
touch database/database.sqlite   # Windows: New-Item database/database.sqlite
php artisan migrate
cd ..
npm install                   # repo root, only if node_modules is missing
VITE_API_URL=/api/v1 npm run build:web
# Windows PowerShell: $env:VITE_API_URL='/api/v1'; npm run build:web
rm -rf server/public/webapp && mkdir -p server/public/webapp
cp -R dist/web/. server/public/webapp/ && rm -f server/public/webapp/manifest.json
# Windows PowerShell: Remove-Item server\public\webapp -Recurse -Force -ErrorAction SilentlyContinue;
#   New-Item -ItemType Directory server\public\webapp -Force | Out-Null;
#   Get-ChildItem dist\web -Force | Copy-Item -Destination server\public\webapp -Recurse -Force;
#   Remove-Item server\public\webapp\manifest.json -Force -ErrorAction SilentlyContinue
cd server
php artisan serve             # http://127.0.0.1:8000 -> redirects to /web/*
```

That is exactly what `deploy-cpanel` does for the web UI (root
`build:web` with same-origin `VITE_API_URL=/api/v1`, Google client id
still from the root `.env`, `dist/web` copied into
`server/public/webapp/`); there is no server `npm run build` step any
more. Re-run the web build + copy after changing `src/web`.

Signing up (web `/web/signup` or API) provisions an organization, a
"Personal" space, and a "Quick Saves" collection for the new user.

Tests: `php artisan test` (SQLite in-memory, no frontend build needed).

## Web routes

Visitors get the old `src/web` SPA. Laravel serves its built files from
`public/webapp/` under `/web/*` and the SPA talks to the same-origin
`/api/v1`. The former Inertia pages (`/login`, `/app`, `/account`, ...
as server-rendered routes) are no longer routed — use the `/web/*`
equivalents.

| Route | What |
| --- | --- |
| `/` | Redirects to the old web UI at `/web/` |
| `/web/*` | Old `src/web` SPA (landing, login, signup, dashboard, account/settings/team/billing, import/export, share and invite screens as implemented in `src/web`) |
| `/web/login` | Login; prefilled with the default demo user while `DEMO_USER_ENABLED=true` (see First upload) |
| `/api/v1/*` | JSON API (below), also used by the Chrome extension |

The Google button in the old UI only works when the site's origin is
authorized for the Google client: in Google Cloud Console, add
`https://letsmarknow.riseup-asia.co` (and `http://127.0.0.1:8000` /
`http://localhost:8000` for local testing) to the OAuth client's
**Authorized JavaScript origins**. The client id is baked into the SPA
at build time from `VITE_GOOGLE_CLIENT_ID` in the repo-root `.env` and
must match the server's `GOOGLE_CLIENT_ID`; after changing either,
rebuild and redeploy.

## API overview (`/api/v1`)

All API responses use the `{ "data": ... }` envelope the extension client
expects. Authenticated endpoints take a Sanctum bearer token
(`Authorization: Bearer <token>`, issued by signup/signin) and accept an
optional `X-Organization-Id` header; without it, the user's first
organization is used. Run `php artisan route:list` for the exact, current
endpoint list — the route definitions live in `routes/api.php` plus the
`routes/api-*.php` modules.

| Group | Endpoints |
| --- | --- |
| Health | `GET /health` (no auth; reports database status) |
| Auth | `POST /auth/signup`, `POST /auth/signin`, `POST /auth/signout`, `GET /user`, `POST /auth/google` |
| Core CRUD | `organizations`, `spaces`, `collections`, `groups`, `items` (full REST resources, organization-scoped) |
| Shares | `shares` CRUD + `POST /shares/publish`, `/{share}/revoke`, `/{share}/rotate-slug`; public `GET /public/shares/{slug}`, `/unlock`, `/contents`, `/click` |
| Members | `GET/PATCH/DELETE /organizations/{id}/members...`, invites (`/organizations/{id}/invites`, `POST /invites/accept`), `POST /organizations/{id}/leave` |
| Workspace | `history` (+ `/{id}/undo`, `/{id}/redo`), `trash` (restore/empty), `next-items` queue (+ `poll`, `reorder`, `complete`), `GET /search`, `POST /bulk/items`, `POST /sessions/save` (+ `/preview`), `tags` CRUD + item tag attach/detach, `mindmap-layout` |
| Import/export | `POST /import/preview`, `POST /import/commit`, `GET|POST /export` |
| Account | `GET/PATCH /account`, `POST /account/password` |
| Misc | `GET /flags`, `POST /flags/evaluate`, `bug-reports` (create/list/show) |
| Billing | `GET /billing/plans`, `GET /billing/entitlements`, `POST /billing/checkout`, `POST /billing/license/redeem` |

Honest limits, by design:

- **Google sign-in is optional.** It only works when `GOOGLE_CLIENT_ID` is
  set in the server `.env`, `VITE_GOOGLE_CLIENT_ID` (same id) was in the
  repo-root `.env` at web-build time, and the site origin is an
  Authorized JavaScript origin for that client (see Web routes); left
  empty, the endpoint fails closed.
- **Billing has no provider yet.** No payment provider is integrated and
  there is no fake checkout: with `BILLING_PROVIDER` empty, checkout returns
  `503 provider_not_configured`. The old Fastify fake billing/licensing was
  intentionally not ported.

## cPanel one-time setup

Only two things are manual, once: the subdomain and PHP version.
Everything else (production `.env`, APP_KEY, deploy token, database,
migrations) is automated by the deploy zip.

1. **Subdomain + document root.** The deploy zip unzips into one folder,
   `letsmarknow/`, with everything inside it. In cPanel > Domains (or
   Subdomains), create `letsmarknow.riseup-asia.co` and set its document
   root to `letsmarknow/public`, e.g. `/home/USER/letsmarknow/public`.
   The document root must be `letsmarknow/public` — never `letsmarknow/`
   itself, otherwise `.env` and the rest of the app would be
   web-accessible. There is no `server/` folder on cPanel.
2. **PHP version.** In cPanel > MultiPHP Manager, set the subdomain to
   PHP 8.2 or newer. In MultiPHP INI Editor / Select PHP Version, make sure
   these extensions are enabled: `mbstring`, `xml` (dom), `curl`, `zip`,
   `bcmath`, `pdo_sqlite`, `sqlite3`, `fileinfo`, `tokenizer`, `openssl`,
   `ctype`, `json`. (`pdo_mysql` only if you choose the MySQL override.)
3. **Cron job (optional, for the scheduler).** In cPanel > Cron Jobs, add
   a job that runs **every minute**:

   ```
   php /home/USER/letsmarknow/artisan schedule:run >> /dev/null 2>&1
   ```

   Use a PHP 8.2+ binary: if plain `php` on your host is older, use the
   versioned path your host provides (check in cPanel Terminal with
   `php -v` and `which php`, e.g. `/opt/cpanel/ea-php82/root/usr/bin/php`).
   The site itself works without cron; it only drives scheduled
   housekeeping.
4. **Permissions.** `letsmarknow/storage/`, `letsmarknow/bootstrap/cache/`
   and `letsmarknow/database/` must be writable by the web server
   (usually `755`/`775` after extraction; fix in File Manager if you see
   permission errors). The SQLite file is created inside `database/`.

No MySQL database to create, no `.env` to edit, no APP_KEY to generate:
`deploy-cpanel` auto-generates the production `server/.env` (SQLite,
random APP_KEY, production URL) on first build and reuses it after that.

**Optional MySQL override.** SQLite is the automated default and is
enough for this app. If you ever want MySQL instead: create the database
and user in cPanel > MySQL Databases (add user with **All Privileges**),
then set `DB_CONNECTION=mysql` plus `DB_HOST`/`DB_PORT`/`DB_DATABASE`/
`DB_USERNAME`/`DB_PASSWORD` in `server/.env` before building. A MySQL
`.env` is respected as-is and never silently overridden; to switch back
to automated SQLite, rebuild with `-AutoEnv`/`--auto-env` (below).

## First upload (manual, one time)

One command builds everything. Self-update matches the wp-exam pattern:
the first zip goes up by hand carrying the bootstrap deploy-auth hash,
then every later deploy is one command against the endpoint. The
plaintext deploy token never goes to the server; only its SHA-256 hash
does.

1. Build the zip — plain, no switches, no preparation:

   ```powershell
   .\deploy-cpanel.ps1
   ```

   ```sh
   ./deploy-cpanel.sh
   ```

   Every build automatically runs `composer install --no-dev` in
   `server/`, builds the old web UI from the repo root
   (`VITE_API_URL=/api/v1 npm run build:web`, Google client id from the
   root `.env`; root dependencies are installed first only if root
   `node_modules` is missing), and copies `dist/web` into
   `server/public/webapp/` (stale webapp cleaned first, `manifest.json`
   removed if present) so the zip includes `public/webapp/**`. There is
   no server Inertia build. On the first build it also automatically:
   - generates the production `server/.env` if missing or still a
     placeholder (SQLite, random `APP_KEY`,
     `APP_URL=https://letsmarknow.riseup-asia.co`) and saves it locally
     so later builds reuse the same APP_KEY;
   - generates the deploy token, saves it to repo-root **`.env.local`**
     (gitignored — root `.env` is tracked in this repo, never put the
     token there), prints it once, and includes the bootstrap auth hash
     in this first zip. Later builds skip the hash automatically.
     (`-IncludeBootstrapAuth`/`--include-bootstrap-auth` forces including
     it, e.g. for a fresh server; `scripts/init-deploy-auth` still exists
     for manual token rotation with `-Force`/`--force`.)

2. In cPanel File Manager, upload the zip into your **home folder**
   (the one that holds `public_html`), extract it there, then **delete
   the zip** (it contains `letsmarknow/.env` secrets and the deploy-auth
   hash). Unzipping creates one folder, `letsmarknow/`, with everything
   inside: `app/`, `public/`, `vendor/`, `artisan`, `.env`,
   `database/migrations`, `version.json`, `public/webapp` (the old web
   UI). Point the subdomain document root at `letsmarknow/public`.
3. Open `https://letsmarknow.riseup-asia.co/` once. The SQLite database
   file (`letsmarknow/database/database.sqlite`, folders included) is
   **auto-created**, and pending migrations plus the idempotent
   plans/feature-flags seed run **automatically on the first request** —
   no Terminal step. A flag file in `letsmarknow/storage/app/` records
   the applied migration hash, so it does not run again unless new
   migration files arrive or the database file is deleted.
   The seed also creates the **default demo user**
   `demo@riseup-asia.co` / `LetsMarkNow@123` (organization, Personal
   space, Quick Saves, sample items), and the old web UI login at
   `/web/login` is prefilled with it for easy first login (`/` redirects
   to `/web/`). **Warning: this is a public default login** — anyone can
   sign in as the demo user. Change its password after login
   (seeding never resets it) or set `DEMO_USER_ENABLED=false` in `.env`
   before real users arrive; that also removes the login prefill.
4. Verify the endpoint answers with your token (from the repo root):

   ```powershell
   .\scripts\auto-deploy.ps1 -VerifyOnly
   ```

   ```sh
   ./scripts/auto-deploy.sh --verify-only
   ```

   Expect `"is_success": true`, `"is_zip_supported": true` and the
   version from `server/version.json`. Also check `/` (redirects to the
   old web UI at `/web/*`) and `/api/v1/health`.

### Troubleshooting: "still setting up its database" 503

That page means auto-migrate could not connect to the configured
database — usually an old hand-made `.env` pointing at a MySQL database
that does not exist. Two fixes, either one:

- **Fastest, on cPanel:** edit `letsmarknow/.env` in File Manager, change
  `DB_CONNECTION=mysql` to `DB_CONNECTION=sqlite`, save, reload the
  site. The SQLite file and tables are created automatically. (The
  `DB_HOST`/`DB_DATABASE`/etc. lines are then ignored.)
- **Rebuild automated:** run `.\deploy-cpanel.ps1 -AutoEnv` (bash:
  `./deploy-cpanel.sh --auto-env`). This backs up your current
  `server/.env` to `server/.env.bak-<date>` locally (never in the zip),
  generates a fresh automated SQLite `.env`, and builds the zip.
  Re-upload and extract over `letsmarknow/` in your home folder, delete
  the zip, reload the site. Note this also generates a new APP_KEY, so
  existing sessions are invalidated — fine before launch, avoid it on a
  site with real users (use the one-line `.env` edit there instead).

## Updating after that (self-update endpoint, one command)

```powershell
.\scripts\auto-deploy.ps1
```

```sh
./scripts/auto-deploy.sh
```

This builds a **flat** zip (`deploy-cpanel -Flat -SkipEnv`: app
contents at the zip root, no `.env`, no database, no deploy-auth;
the same build step rebuilds the old web UI and the zip includes
`public/webapp/**`) and
posts it to `POST /api/v1/system/self-update` with the deploy token
(`LMN_DEPLOY_TOKEN` / `LMN_DEPLOY_URL` from repo-root `.env.local`,
then `.env`, or the environment; default URL
`https://letsmarknow.riseup-asia.co`).
Flags: `-VerifyOnly`/`--verify-only`, `-DryRun`/`--dry-run`,
`-SkipBuild`/`--skip-build`.

The endpoint validates the token (Bearer or `X-Deploy-Token`,
constant-time hash compare), rejects unsafe paths and zips missing
`artisan`, `public/index.php` or `vendor/autoload.php` before
extracting anything, then extracts over the `letsmarknow/` folder **preserving
`.env`, all of `storage/` (including `deploy-auth.json`) and any
SQLite database**. The webapp files extract over `public/webapp/`;
stale hashed assets from older builds may remain because the endpoint
cannot delete files — acceptable, the new `index.html` references the
new hashes. It then runs `php artisan migrate --force`, clears
config/route/view caches, and reports `extracted_count`,
`skipped_protected_count`, the migrate result and the new version.
Maintenance mode is on during extract+migrate and always switched
back off. If migrations fail, the response says files were extracted
but `is_success` is false — check the message, fix, and redeploy.

Manual zip upload still works as a fallback (build without `-Flat`,
extract in your home folder over `letsmarknow/`), but note it overwrites
`letsmarknow/.env` with the zip copy, so keep the local production `.env`
exact or back up the live one first. Live data is in
`letsmarknow/database/database.sqlite` (or MySQL if you chose that
override); the zip never contains a database file and self-update
preserves `.env`, all of `storage/` and any `*.sqlite` file, so no
deploy path can overwrite data. Never run `migrate:fresh` or seeders
against the live database.

**Token rotation:** run `init-deploy-auth` with `-Force`/`--force`,
update `LMN_DEPLOY_TOKEN` in your repo-root `.env.local`, then upload the new
`server/storage/app/deploy-auth.json` to `letsmarknow/storage/app/` on cPanel by
hand (File Manager) — the endpoint deliberately never overwrites it,
so rotation cannot ride an auto-deploy. Verify with `-VerifyOnly`.

## Pointing the Chrome extension at this server

The extension reads its API base from `VITE_API_URL` in the repo-root
`.env` (see root `.env.example`). Once the server is actually deployed and
`/api/v1/health` answers, set:

```ini
VITE_API_URL=https://letsmarknow.riseup-asia.co/api/v1
```

and rebuild the extension. This root `.env` value is for the extension
only: the deploy build overrides it with same-origin
`VITE_API_URL=/api/v1` for the old web UI, so the two never fight. If
Google sign-in is enabled, also set
`VITE_GOOGLE_CLIENT_ID` in the same file to the same client ID as the
server's `GOOGLE_CLIENT_ID` (the web UI build picks it up from there,
and the site origin must be an Authorized JavaScript origin — see Web
routes). The extension already defaults to that URL; it will start working
against the real server as soon as the first manual upload is live.
