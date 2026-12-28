# LetsMarkNow server (Laravel + Inertia)

One Laravel app serving the backend API and the web UI together, built for
cPanel shared hosting: one subdomain, document root `server/public`, PHP 8.2+,
MySQL, and a single cron job. Node is needed only at build time on your own
machine, never on cPanel. There is no long-running worker process.

> **Status: not live yet.** This server was built on 28-Dec-26 on branch
> `feat/laravel-inertia-server-28-Dec-26`. Nothing has been deployed to
> cPanel, and the Chrome extension does not point at it yet. The planned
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

1. **Subdomain + document root.** In cPanel > Domains (or Subdomains),
   create `letsmarknow.riseup-asia.co` and set its document root to the
   extracted app's `server/public` folder, e.g.
   `/home/USER/letsmarknow/server/public`. The document root must be
   `server/public` — never the repo root and never `server/` itself,
   otherwise `.env` and the rest of the app would be web-accessible.
   (If your host forces document roots under `public_html`, extract the zip
   inside that area and still point the document root at `.../server/public`.)
2. **PHP version.** In cPanel > MultiPHP Manager, set the subdomain to
   PHP 8.2 or newer. In MultiPHP INI Editor / Select PHP Version, make sure
   these extensions are enabled: `mbstring`, `xml` (dom), `curl`, `zip`,
   `bcmath`, `pdo_mysql`, `fileinfo`, `tokenizer`, `openssl`, `ctype`, `json`.
3. **MySQL database.** In cPanel > MySQL Databases, create a database and a
   user, add the user to the database with **All Privileges**. cPanel
   prefixes both names with your username, e.g. `USER_letsmarknow`. Note the
   exact database name, username, and password for `.env`.
4. **Production `.env`.** The deploy zip ships `server/.env` (see deploy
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

   SESSION_DRIVER=database
   CACHE_STORE=database
   QUEUE_CONNECTION=database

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
   php /home/USER/letsmarknow/server/artisan schedule:run >> /dev/null 2>&1
   ```

   Use a PHP 8.2+ binary: if plain `php` on your host is older, use the
   versioned path your host provides (check in cPanel Terminal with
   `php -v` and `which php`, e.g. `/opt/cpanel/ea-php82/root/usr/bin/php`).
6. **Permissions.** `server/storage/` and `server/bootstrap/cache/` must be
   writable by the web server (usually `755`/`775` after extraction; fix in
   File Manager if you see permission errors).

## Deploying (each release)

Build the zip locally from the repo root — the scripts run
`composer install --no-dev`, build the frontend assets, and zip `server/`
including `vendor/`, `public/build/`, and `.env`, while excluding
`node_modules`, `database/*.sqlite*`, storage logs/cache/sessions, `tests`,
and `.git`:

```sh
# Linux / macOS / Git Bash
./deploy-cpanel.sh
```

```powershell
# Windows PowerShell 5.1
.\deploy-cpanel.ps1
```

Flags: `--skip-build` / `-SkipBuild` zips without rebuilding (vendor and
`public/build` must already exist); `--allow-example-env` /
`-AllowExampleEnv` ships `.env.example` as `.env` when `server/.env` is
missing (placeholder only — you must then set `APP_KEY`, `APP_URL`, and the
MySQL `DB_*` values on the server before migrating). Without that flag, a
missing `server/.env` fails the script on purpose.

Before building, make sure `server/.env` is the **production** `.env`
(`APP_ENV=production`, `APP_DEBUG=false`, `DB_CONNECTION=mysql`) — the
scripts warn if it does not look like one, because extracting the zip
overwrites the live `.env` with whatever is in the zip.

Then:

1. In cPanel File Manager, upload `letsmarknow-cpanel-<DD-MMM-YY>.zip` into
   the folder that **holds** `server/` (e.g. `/home/USER/letsmarknow/`),
   and extract it there so it creates/updates `server/`.
2. **Delete the zip from cPanel immediately after extracting**, and delete
   your local copy when done. The zip contains `server/.env` with
   production secrets (APP_KEY, database password) — never share it and
   never commit it to git.
3. In cPanel Terminal, run migrations and clear stale caches:

   ```sh
   cd ~/letsmarknow/server
   php artisan migrate --force
   php artisan optimize:clear
   ```

4. Verify: open `https://letsmarknow.riseup-asia.co/`, `/login`, and
   `https://letsmarknow.riseup-asia.co/api/v1/health` (expect
   `"status": "ok"` with `"database": "ok"`).

## Updating an existing install (preserving `.env` and the database)

- **Database:** live data is in MySQL, and the zip never contains a
  database file, so extracting a new zip cannot overwrite your data.
  `php artisan migrate --force` only applies new migrations. Never run
  `migrate:fresh` or seeders against the live database.
- **`.env`:** extraction *does* overwrite `server/.env` with the zip's copy.
  Either keep your local `server/.env` as the exact production copy before
  building the zip, or back up the live `.env` first (download it, or copy
  it outside `server/` in File Manager) and restore it after extracting,
  **before** running migrations.
- **Uploaded files:** anything under `server/storage/app/` on the server is
  preserved — the zip contains only placeholder `.gitignore` files there,
  and extraction does not delete existing files. (For the same reason, files
  removed from the codebase in a new release linger after an overwrite
  extract; if that ever matters, extract into a fresh folder, copy over the
  backed-up `.env` and `storage/app/`, then swap the folders and re-point
  the document root.)
- After every update: `php artisan migrate --force`,
  `php artisan optimize:clear`, then check `/` and `/api/v1/health`.

## Pointing the Chrome extension at this server

The extension reads its API base from `VITE_API_URL` in the repo-root
`.env` (see root `.env.example`). Once the server is actually deployed and
`/api/v1/health` answers, set:

```ini
VITE_API_URL=https://letsmarknow.riseup-asia.co/api/v1
```

and rebuild the extension. If Google sign-in is enabled, also set
`VITE_GOOGLE_CLIENT_ID` in the same file to the same client ID as the
server's `GOOGLE_CLIENT_ID`. Until the deploy is proven live, leave the
extension pointed wherever it points today — this server is **not live
yet**.
