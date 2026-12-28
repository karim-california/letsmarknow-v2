# LetsMarkNow server (Laravel + Inertia)

One Laravel app serving the backend API and the web UI together, built for
cPanel shared hosting: one subdomain, document root `letsmarknow/public`, PHP 8.2+,
MySQL, and a single cron job. Node is needed only at build time on your own
machine, never on cPanel. There is no long-running worker process.

> **Status: not live yet.** Nothing has been deployed to cPanel yet.
> The deploy zip unzips into ONE folder, `letsmarknow/`, holding the
> complete app; pending migrations run automatically on first request.
> The planned
> production address is `https://letsmarknow.riseup-asia.co`.
> The old Fastify `../backend` is untouched and stays until this reaches
> parity and is proven live.

Stack: Laravel 13, PHP 8.2+ (developed on 8.3), Inertia.js + React +
Tailwind 4, Sanctum bearer tokens for the Chrome extension, session cookie
for the web UI, SQLite locally, MySQL on cPanel.

Data hierarchy: Organization > Space > Collection > Group > Item, plus tags.

## Local development

```sh
cd server
composer install
cp .env.example .env          # Windows PowerShell: Copy-Item .env.example .env
php artisan key:generate
touch database/database.sqlite   # Windows: New-Item database/database.sqlite
php artisan migrate
npm install
npm run build                 # or: npm run dev (hot reload, second terminal)
php artisan serve             # http://127.0.0.1:8000
```

Signing up (web `/signup` or API) provisions an organization, a "Personal"
space, and a "Quick Saves" collection for the new user.

Tests: `php artisan test` (SQLite in-memory, no frontend build needed).

## Web routes

| Route | What |
| --- | --- |
| `/` | Landing page |
| `/login`, `/signup`, `/logout` | Session auth |
| `/app` | Dashboard (auth): spaces, collections, groups, items |
| `/account`, `/settings`, `/team`, `/billing` | Account, settings, members/invites, billing pages (auth) |
| `/import-export` | Import/export UI (auth) |
| `/invite/{token}` | Invite landing page |
| `/share/{slug}` | Public share page (password unlock if set) |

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
  set in `.env` (see below); left empty, the endpoint fails closed.
- **Billing has no provider yet.** No payment provider is integrated and
  there is no fake checkout: with `BILLING_PROVIDER` empty, checkout returns
  `503 provider_not_configured`. The old Fastify fake billing/licensing was
  intentionally not ported.

## cPanel one-time setup

Do this once, before the first deploy. Replace `USER` with your cPanel
username and adjust paths to where you extract the deploy zip.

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
   `bcmath`, `pdo_mysql`, `fileinfo`, `tokenizer`, `openssl`, `ctype`, `json`.
3. **MySQL database.** In cPanel > MySQL Databases, create a database and a
   user, add the user to the database with **All Privileges**. cPanel
   prefixes both names with your username, e.g. `USER_letsmarknow`. Note the
   exact database name, username, and password for `.env`.
4. **Production `.env`.** The deploy zip ships it as `letsmarknow/.env` (see deploy
   steps). It must contain production values like:

   ```ini
   APP_NAME=LetsMarkNow
   APP_ENV=production
   APP_DEBUG=false
   APP_KEY=base64:...        # generate once, keep stable across deploys
   APP_URL=https://letsmarknow.riseup-asia.co

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=USER_letsmarknow
   DB_USERNAME=USER_letsmarknow
   DB_PASSWORD=...

   SESSION_DRIVER=file
   CACHE_STORE=file
   QUEUE_CONNECTION=sync
   AUTO_MIGRATE=true

   # Optional: Google sign-in. Leave empty to disable it (endpoint fails
   # closed). When set, it must match the extension's VITE_GOOGLE_CLIENT_ID.
   GOOGLE_CLIENT_ID=

   # Leave empty until a real billing provider is integrated.
   BILLING_PROVIDER=
   ```

   `APP_KEY` encrypts sessions/cookies: generate it once
   (`php artisan key:generate` locally, or copy the value from your local
   production `.env`) and never change it on a live site, or existing
   sessions and encrypted data break.
5. **Cron job.** In cPanel > Cron Jobs, add a job that runs **every
   minute** (Laravel scheduler; also drains the database queue housekeeping):

   ```
   php /home/USER/letsmarknow/artisan schedule:run >> /dev/null 2>&1
   ```

   Use a PHP 8.2+ binary: if plain `php` on your host is older, use the
   versioned path your host provides (check in cPanel Terminal with
   `php -v` and `which php`, e.g. `/opt/cpanel/ea-php82/root/usr/bin/php`).
6. **Permissions.** `letsmarknow/storage/` and `letsmarknow/bootstrap/cache/` must be
   writable by the web server (usually `755`/`775` after extraction; fix in
   File Manager if you see permission errors).

## First upload (manual, one time)

Self-update matches the wp-exam pattern: the first zip goes up by hand
carrying the bootstrap deploy-auth hash, then every later deploy is one
command against the endpoint. The plaintext deploy token never goes to
the server; only its SHA-256 hash does.

1. Generate the deploy token (once; `-Force`/`--force` rotates it):

   ```powershell
   .\scripts\init-deploy-auth.ps1
   ```

   ```sh
   ./scripts/init-deploy-auth.sh
   ```

   This writes `server/storage/app/deploy-auth.json` (hash only,
   gitignored) and prints `LMN_DEPLOY_TOKEN=...`. Put that line in the
   **repo-root** `.env` (gitignored) on your machine. Never commit it.

2. Make sure `server/.env` is the production `.env` (MySQL values from
   the one-time setup above), then build the first zip **with bootstrap
   auth**:

   ```powershell
   .\deploy-cpanel.ps1 -IncludeBootstrapAuth
   ```

   ```sh
   ./deploy-cpanel.sh --include-bootstrap-auth
   ```

3. In cPanel File Manager, upload the zip into your **home folder**
   (the one that holds `public_html`), extract it there, then **delete
   the zip** (it contains `letsmarknow/.env` secrets and the deploy-auth
   hash). Unzipping creates one folder, `letsmarknow/`, with everything
   inside: `app/`, `public/`, `vendor/`, `artisan`, `.env`,
   `database/migrations`, `version.json`, `public/build`. Point the
   subdomain document root at `letsmarknow/public`.
4. Open `https://letsmarknow.riseup-asia.co/` once. Pending migrations
   (and the idempotent plans/feature-flags seed) run **automatically on
   the first request** — no Terminal step. A flag file in
   `letsmarknow/storage/app/` records the applied migration hash, so it
   does not run again unless new migration files arrive. If the
   database settings in `.env` are wrong, the page shows a plain
   "still setting up" 503 and the error is logged; fix `.env` and reload.

5. Verify the endpoint answers with your token (from the repo root):

   ```powershell
   .\scripts\auto-deploy.ps1 -VerifyOnly
   ```

   ```sh
   ./scripts/auto-deploy.sh --verify-only
   ```

   Expect `"is_success": true`, `"is_zip_supported": true` and the
   version from `server/version.json`. Also check `/` and
   `/api/v1/health`.

## Updating after that (self-update endpoint, one command)

```powershell
.\scripts\auto-deploy.ps1
```

```sh
./scripts/auto-deploy.sh
```

This builds a **flat** zip (`deploy-cpanel -Flat -SkipEnv`: app
contents at the zip root, no `.env`, no database, no deploy-auth) and
posts it to `POST /api/v1/system/self-update` with the deploy token
(`LMN_DEPLOY_TOKEN` / `LMN_DEPLOY_URL` from repo-root `.env` or the
environment; default URL `https://letsmarknow.riseup-asia.co`).
Flags: `-VerifyOnly`/`--verify-only`, `-DryRun`/`--dry-run`,
`-SkipBuild`/`--skip-build`.

The endpoint validates the token (Bearer or `X-Deploy-Token`,
constant-time hash compare), rejects unsafe paths and zips missing
`artisan`, `public/index.php` or `vendor/autoload.php` before
extracting anything, then extracts over the `letsmarknow/` folder **preserving
`.env`, all of `storage/` (including `deploy-auth.json`) and any
SQLite database**, runs `php artisan migrate --force`, clears
config/route/view caches, and reports `extracted_count`,
`skipped_protected_count`, the migrate result and the new version.
Maintenance mode is on during extract+migrate and always switched
back off. If migrations fail, the response says files were extracted
but `is_success` is false — check the message, fix, and redeploy.

Manual zip upload still works as a fallback (build without `-Flat`,
extract in your home folder over `letsmarknow/`), but note it overwrites
`letsmarknow/.env` with the zip copy, so keep the local production `.env`
exact or back up the live one first. Live data is in MySQL and the zip
never contains a database file, so no deploy path can overwrite data.
Never run `migrate:fresh` or seeders against the live database.

**Token rotation:** run `init-deploy-auth` with `-Force`/`--force`,
update `LMN_DEPLOY_TOKEN` in your repo-root `.env`, then upload the new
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

and rebuild the extension. If Google sign-in is enabled, also set
`VITE_GOOGLE_CLIENT_ID` in the same file to the same client ID as the
server's `GOOGLE_CLIENT_ID`. The extension already defaults to that URL; it will start working
against the real server as soon as the first manual upload is live.
