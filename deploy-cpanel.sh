#!/usr/bin/env bash
# Build a cPanel deploy zip for the LetsMarkNow Laravel server + old web UI.
# Visitors see the old src/web SPA at /web/* (/ redirects there); the
# Inertia pages are no longer routed and are not built for deploy.
#
# Usage:
#   ./deploy-cpanel.sh                      # FULLY AUTOMATED first deploy: auto-creates
#                                           # production server/.env (SQLite) and the deploy
#                                           # token if missing, then build + zip
#   ./deploy-cpanel.sh --auto-env           # regenerate automated SQLite server/.env
#                                           # (old one backed up to server/.env.bak-<date>)
#   ./deploy-cpanel.sh --skip-build         # zip only (vendor/ and
#                                           # server/public/webapp/index.html must exist)
#   ./deploy-cpanel.sh --allow-example-env  # legacy: ship .env.example as .env (not automated)
#   ./deploy-cpanel.sh --flat               # server contents at zip root (app/, public/,
#                                           # vendor/, artisan, version.json, ...), no server/ prefix
#   ./deploy-cpanel.sh --skip-env           # no .env in the zip at all (auto-deploy;
#                                           # the .env already on the server stays untouched)
#   ./deploy-cpanel.sh --include-bootstrap-auth
#                                           # also ship storage/app/deploy-auth.json
#                                           # (hash only; auto-created if missing).
#                                           # Plain non-flat builds auto-include it on the
#                                           # first build only; later builds skip it.
#   ./deploy-cpanel.sh --output <name-or-path>
#                                           # zip filename (repo root) or path override
#
# Default output: letsmarknow-cpanel-<DD-MMM-YY>.zip in the repo root.
# Unzipping it creates ONE folder, letsmarknow/, holding the complete app
# (app/, public/, vendor/, artisan, .env, database/migrations, version.json,
# public/webapp). Upload it to your cPanel home folder, extract it there,
# and point the subdomain document root at letsmarknow/public. Pending
# migrations run automatically on the first request - no Terminal step.
# With --flat, the app contents sit at the zip root for the self-update
# endpoint, which extracts them over the letsmarknow/ folder on the server.
# The auto-deploy combination is: --flat --skip-env
#
# Build (unless --skip-build): composer install --no-dev in server/, then
# the old web UI from the repo root - VITE_API_URL=/api/v1 npm run
# build:web (same-origin API; the Google client id still comes from the
# root .env as today) - and dist/web is copied into server/public/webapp/
# (stale webapp cleaned first, manifest.json removed if present), so both
# the manual letsmarknow/ zip and the --flat auto-deploy zip include
# public/webapp/**. The server Inertia build (server npm run build) is
# dropped: nothing served needs public/build any more.
#
# Excluded: node_modules, database/*.sqlite*, storage logs/cache/sessions
# (plus compiled views, testing and inertia-devtools artifacts), tests, .git,
# bootstrap/cache/*.php, .phpunit.result.cache, .env.* backups (except
# .env.example), storage/app/deploy-auth.json (unless bootstrap auth is
# included), server/.env.bak-* backups, any stale public/build (old Inertia
# assets, not shipped), public/webapp/manifest.json, and the public/storage
# symlink (recreate with "php artisan storage:link" on the server if ever
# needed).
set -euo pipefail

SKIP_BUILD=0
AUTO_ENV=0
ALLOW_EXAMPLE_ENV=0
FLAT=0
INCLUDE_BOOTSTRAP_AUTH=0
SKIP_ENV=0
OUTPUT=""

while [ $# -gt 0 ]; do
    case "$1" in
        --skip-build) SKIP_BUILD=1 ;;
        --auto-env) AUTO_ENV=1 ;;
        --allow-example-env) ALLOW_EXAMPLE_ENV=1 ;;
        --flat) FLAT=1 ;;
        --include-bootstrap-auth) INCLUDE_BOOTSTRAP_AUTH=1 ;;
        --skip-env) SKIP_ENV=1 ;;
        --output)
            [ $# -ge 2 ] || { echo "ERROR: --output needs a filename or path." >&2; exit 2; }
            OUTPUT="$2"
            shift
            ;;
        --output=*) OUTPUT="${1#--output=}" ;;
        -h|--help)
            awk 'NR == 1 { next } /^set -euo/ { exit } { sub(/^# ?/, ""); print }' "$0"
            exit 0
            ;;
        *)
            echo "ERROR: unknown argument: $1" >&2
            echo "Usage: $0 [--auto-env] [--skip-build] [--allow-example-env] [--flat] [--skip-env] [--include-bootstrap-auth] [--output <name-or-path>]" >&2
            exit 2
            ;;
    esac
    shift
done

if [ "$SKIP_ENV" -eq 1 ] && [ "$ALLOW_EXAMPLE_ENV" -eq 1 ]; then
    echo "ERROR: --skip-env and --allow-example-env cannot be combined." >&2
    exit 2
fi
if [ "$SKIP_ENV" -eq 1 ] && [ "$AUTO_ENV" -eq 1 ]; then
    echo "ERROR: --skip-env and --auto-env cannot be combined." >&2
    exit 2
fi
if [ -n "$OUTPUT" ] && [ -z "${OUTPUT##*/}" ]; then
    echo "ERROR: --output needs a filename or path, not a folder: $OUTPUT" >&2
    exit 2
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SERVER_DIR="$SCRIPT_DIR/server"
DATE_TAG="$(date +%d-%b-%y)"
ZIP_NAME="letsmarknow-cpanel-${DATE_TAG}.zip"
ZIP_PATH="$SCRIPT_DIR/$ZIP_NAME"
if [ -n "$OUTPUT" ]; then
    case "$OUTPUT" in
        /*) ZIP_PATH="$OUTPUT" ;;            # absolute path, as given
        */*) ZIP_PATH="$PWD/$OUTPUT" ;;      # relative path, from the caller
        *) ZIP_PATH="$SCRIPT_DIR/$OUTPUT" ;; # bare filename, in the repo root
    esac
    ZIP_NAME="$(basename "$ZIP_PATH")"
fi

# Zip entry prefix: default wraps everything in one letsmarknow/ folder,
# --flat puts the app contents (app/, public/, vendor/, artisan,
# version.json, ...) at zip root for the self-update endpoint.
STAGE_DIR=""
if [ "$FLAT" -eq 1 ]; then
    ENTRY_PREFIX=""
    ZIP_ROOT_DIR="$SERVER_DIR"
    ZIP_SOURCE="."
else
    ENTRY_PREFIX="letsmarknow/"
    # Stage a letsmarknow -> server symlink so the zip command stores
    # letsmarknow/... entries without copying vendor/.
    STAGE_DIR="$(mktemp -d)"
    ln -s "$SERVER_DIR" "$STAGE_DIR/letsmarknow"
    ZIP_ROOT_DIR="$STAGE_DIR"
    ZIP_SOURCE="letsmarknow"
fi
DEPLOY_AUTH_PATH="$SERVER_DIR/storage/app/deploy-auth.json"

fail() {
    echo "ERROR: $*" >&2
    exit 1
}

[ -d "$SERVER_DIR" ] || fail "server/ folder not found at $SERVER_DIR"
[ -f "$SERVER_DIR/composer.json" ] || fail "server/composer.json not found - is this the letsmarknow-v2 repo root?"
[ -f "$SCRIPT_DIR/package.json" ] || fail "package.json not found at the repo root - is this the letsmarknow-v2 repo root? (the old web UI builds from there)"

# --- Automated first-deploy setup -------------------------------------------
# Plain "./deploy-cpanel.sh" does everything: production server/.env
# (SQLite, random APP_KEY) and the deploy token are auto-created when
# missing, so the zip works after extract + document root + open site.
# No MySQL creation, no manual .env editing, no init-deploy-auth step.
ROOT_ENV_LOCAL="$SCRIPT_DIR/.env.local"

env_value_from() {
    # env_value_from <file> <KEY>: print value or nothing.
    [ -f "$1" ] || return 0
    awk -F= -v key="$2" '$1 == key { sub(/^[^=]*=/, ""); print; exit }' "$1" | tr -d '\r'
}

random_base64_32() {
    if command -v openssl >/dev/null 2>&1; then
        openssl rand -base64 32 | tr -d '\n'
    else
        head -c 32 /dev/urandom | base64 | tr -d '\n'
    fi
}

random_hex_32() {
    if command -v openssl >/dev/null 2>&1; then
        openssl rand -hex 32
    else
        head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n'
    fi
}

sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        printf '%s' "$1" | sha256sum | cut -d' ' -f1
    elif command -v shasum >/dev/null 2>&1; then
        printf '%s' "$1" | shasum -a 256 | cut -d' ' -f1
    else
        printf '%s' "$1" | openssl dgst -sha256 | sed 's/^.*= //'
    fi
}

backup_server_env() {
    [ -f "$SERVER_DIR/.env" ] || return 0
    backup="$SERVER_DIR/.env.bak-$DATE_TAG"
    n=2
    while [ -e "$backup" ]; do
        backup="$SERVER_DIR/.env.bak-$DATE_TAG-$n"
        n=$((n + 1))
    done
    cp "$SERVER_DIR/.env" "$backup"
    echo "==> Backed up existing server/.env to server/$(basename "$backup") (local only, never in the zip)"
}

generate_automated_env() {
    # Persist as server/.env so later builds reuse the same APP_KEY.
    app_key="base64:$(random_base64_32)"
    cat > "$SERVER_DIR/.env" <<EOF
APP_NAME=LetsMarkNow
APP_ENV=production
APP_KEY=$app_key
APP_DEBUG=false
APP_URL=https://letsmarknow.riseup-asia.co

APP_LOCALE=en
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=en_US

# Pending migrations run automatically on first request (no Terminal step).
AUTO_MIGRATE=true

# Default demo user seeded on first request, old web UI login (/web/login) prefilled.
# PUBLIC default login: change its password or set false before real users.
DEMO_USER_ENABLED=true

APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12

LOG_CHANNEL=stack
LOG_STACK=single
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=warning

# Automated default: SQLite file inside the app, auto-created on first
# request. No MySQL database needs to be created by hand.
DB_CONNECTION=sqlite
# Optional MySQL override (create database/user in cPanel first):
# DB_CONNECTION=mysql
# DB_HOST=127.0.0.1
# DB_PORT=3306
# DB_DATABASE=cpaneluser_letsmarknow
# DB_USERNAME=cpaneluser_letsmarknow
# DB_PASSWORD=

SESSION_DRIVER=file
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=sync
CACHE_STORE=file

MAIL_MAILER=log
MAIL_FROM_ADDRESS="hello@example.com"
MAIL_FROM_NAME="\${APP_NAME}"

VITE_APP_NAME="\${APP_NAME}"

# Google sign-in (ID token audience). Leave empty to disable; endpoint fails closed.
GOOGLE_CLIENT_ID=
# Billing provider is not configured yet (checkout returns 503 provider_not_configured).
BILLING_PROVIDER=
EOF
    echo "==> Auto-generated production server/.env (SQLite, random APP_KEY, APP_URL=https://letsmarknow.riseup-asia.co)"
    echo "    Saved as server/.env so later builds reuse the same APP_KEY. Never commit it."
}

env_is_placeholder() {
    # Example/placeholder .env: no APP_KEY, localhost/example URL, or
    # placeholder database name. Such a file can never work in production.
    [ -f "$SERVER_DIR/.env" ] || return 0
    key="$(env_value_from "$SERVER_DIR/.env" APP_KEY)"
    [ -n "$key" ] || return 0
    url="$(env_value_from "$SERVER_DIR/.env" APP_URL)"
    case "$url" in
        *localhost*|*example.com*|"") return 0 ;;
    esac
    db="$(env_value_from "$SERVER_DIR/.env" DB_DATABASE)"
    case "$db" in
        cpaneluser_*|USER_*|your_*|placeholder*) return 0 ;;
    esac
    return 1
}

init_deploy_auth() {
    # Same as scripts/init-deploy-auth.sh, plus saving the token to the
    # repo-root .env.local (gitignored; root .env is tracked in this repo,
    # so the token must never go there). Token printed once, here.
    token="$(random_hex_32)"
    token_hash="$(sha256_of "$token")"
    created_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    mkdir -p "$(dirname "$DEPLOY_AUTH_PATH")"
    printf '{\n    "token_sha256": "%s",\n    "created_at": "%s"\n}\n' \
        "$token_hash" "$created_at" > "$DEPLOY_AUTH_PATH"
    if [ -f "$ROOT_ENV_LOCAL" ] && [ -n "$(env_value_from "$ROOT_ENV_LOCAL" LMN_DEPLOY_TOKEN)" ]; then
        # Replace the old token line, keep everything else.
        tmp_env="$(mktemp)"
        awk -F= '$1 != "LMN_DEPLOY_TOKEN"' "$ROOT_ENV_LOCAL" > "$tmp_env"
        mv "$tmp_env" "$ROOT_ENV_LOCAL"
    fi
    printf 'LMN_DEPLOY_TOKEN=%s\n' "$token" >> "$ROOT_ENV_LOCAL"
    echo "==> Auto-generated deploy token (first build):"
    echo "      LMN_DEPLOY_TOKEN=$token"
    echo "    Saved to repo-root .env.local (gitignored); hash in server/storage/app/deploy-auth.json."
    echo "    Keep it secret, never commit it. Later deploys: ./scripts/auto-deploy.sh"
}

# Bootstrap auth: explicit flag always ships it (auto-creating if missing);
# plain non-flat builds auto-create + ship it on the first build only.
# Flat auto-deploy zips never carry it (the endpoint preserves the live one).
if [ ! -f "$DEPLOY_AUTH_PATH" ] && { [ "$INCLUDE_BOOTSTRAP_AUTH" -eq 1 ] || [ "$FLAT" -eq 0 ]; }; then
    init_deploy_auth
    INCLUDE_BOOTSTRAP_AUTH=1
fi

# --- Decide which .env goes into the zip -----------------------------------
ENV_SOURCE=""
ENV_IS_EXAMPLE=0
if [ "$SKIP_ENV" -eq 1 ]; then
    echo "==> --skip-env: no .env will be put in the zip (auto-deploy; the .env already on the server stays untouched)"
elif [ "$AUTO_ENV" -eq 1 ]; then
    backup_server_env
    generate_automated_env
    ENV_SOURCE="$SERVER_DIR/.env"
elif [ "$ALLOW_EXAMPLE_ENV" -eq 1 ] && [ ! -f "$SERVER_DIR/.env" ]; then
    [ -f "$SERVER_DIR/.env.example" ] || fail "server/.env is missing and server/.env.example does not exist either."
    ENV_SOURCE="$SERVER_DIR/.env.example"
    ENV_IS_EXAMPLE=1
    echo "WARNING: shipping server/.env.example as ${ENTRY_PREFIX}.env (--allow-example-env, legacy)."
    echo "         Prefer plain ./deploy-cpanel.sh: it auto-generates a working production .env."
elif [ ! -f "$SERVER_DIR/.env" ]; then
    generate_automated_env
    ENV_SOURCE="$SERVER_DIR/.env"
elif env_is_placeholder; then
    echo "==> server/.env is still an example/placeholder; replacing it with an automated production .env"
    backup_server_env
    generate_automated_env
    ENV_SOURCE="$SERVER_DIR/.env"
else
    ENV_SOURCE="$SERVER_DIR/.env"
fi

# Sanity-warn (never fail) if a real .env does not look production-ready.
# Only non-secret keys are inspected, and their values are never printed.
if [ "$SKIP_ENV" -eq 0 ] && [ "$ENV_IS_EXAMPLE" -eq 0 ]; then
    [ "$(env_value_from "$SERVER_DIR/.env" APP_ENV)" = "production" ] || echo "WARNING: server/.env APP_ENV is not 'production'."
    [ "$(env_value_from "$SERVER_DIR/.env" APP_DEBUG)" = "false" ] || echo "WARNING: server/.env APP_DEBUG is not 'false'."
    if [ "$(env_value_from "$SERVER_DIR/.env" DB_CONNECTION)" = "mysql" ]; then
        echo "NOTE: server/.env uses MySQL, so that database/user must already exist in cPanel."
        echo "      For fully automated SQLite instead, re-run with --auto-env (old .env is backed up)."
    fi
fi

# --- Build ------------------------------------------------------------------
# composer install for the Laravel server, then the OLD web UI (src/web)
# from the repo root. The server Inertia build is dropped: visitors get
# the old SPA at /web/* and nothing served needs public/build.
WEBAPP_DIR="$SERVER_DIR/public/webapp"
if [ "$SKIP_BUILD" -eq 0 ]; then
    echo "==> composer install --no-dev (in server/)"
    (cd "$SERVER_DIR" && composer install --no-dev --optimize-autoloader --no-interaction)
    if [ ! -d "$SCRIPT_DIR/node_modules" ]; then
        echo "==> root node_modules missing: installing root dependencies first"
        if [ -f "$SCRIPT_DIR/package-lock.json" ]; then
            (cd "$SCRIPT_DIR" && npm ci)
        else
            (cd "$SCRIPT_DIR" && npm install)
        fi
    fi
    # Same-origin API for the deployed SPA, whatever VITE_API_URL the root
    # .env holds for the extension. Other root .env values (e.g. the
    # Google client id) are still picked up by Vite as today.
    echo "==> VITE_API_URL=/api/v1 npm run build:web (in repo root, old src/web UI)"
    (cd "$SCRIPT_DIR" && VITE_API_URL=/api/v1 npm run build:web)
    [ -f "$SCRIPT_DIR/dist/web/index.html" ] || fail "dist/web/index.html is missing after npm run build:web - the old web UI build did not produce dist/web."
    echo "==> Copying dist/web into server/public/webapp/ (cleaning stale webapp first)"
    rm -rf "$WEBAPP_DIR"
    mkdir -p "$WEBAPP_DIR"
    cp -R "$SCRIPT_DIR/dist/web/." "$WEBAPP_DIR/"
    # Extension manifest must never ship in the web app (webCleanPlugin
    # already removes it from dist/web; this is belt-and-braces).
    rm -f "$WEBAPP_DIR/manifest.json"
else
    echo "==> --skip-build: not running composer install or the old web UI build"
fi

[ -f "$SERVER_DIR/vendor/autoload.php" ] || fail "server/vendor/autoload.php is missing. Run without --skip-build so composer install --no-dev runs first."
if [ ! -f "$WEBAPP_DIR/index.html" ]; then
    if [ "$SKIP_BUILD" -eq 1 ]; then
        fail "--skip-build: server/public/webapp/index.html is missing, so the zip would ship without the old web UI. Run without --skip-build so VITE_API_URL=/api/v1 npm run build:web runs and dist/web is copied into server/public/webapp/ first."
    fi
    fail "server/public/webapp/index.html is missing after the old web UI build/copy step."
fi

# --- Zip --------------------------------------------------------------------
rm -f "$ZIP_PATH"
echo "==> Creating $ZIP_PATH"

zip_with_zip_command() {
    (
        cd "$ZIP_ROOT_DIR"
        # ${ENTRY_PREFIX} is "server/" by default and "" with --flat, so the
        # same exclusion list works for both layouts. .env and
        # storage/app/deploy-auth.json are always excluded here and re-added
        # below only when the chosen mode ships them.
        zip -q -r "$ZIP_PATH" "$ZIP_SOURCE" \
            -x "${ENTRY_PREFIX}node_modules/*" \
            -x "*/node_modules/*" \
            -x "${ENTRY_PREFIX}database/*.sqlite*" \
            -x "${ENTRY_PREFIX}storage/logs/*" \
            -x "${ENTRY_PREFIX}storage/framework/cache/*" \
            -x "${ENTRY_PREFIX}storage/framework/sessions/*" \
            -x "${ENTRY_PREFIX}storage/framework/testing/*" \
            -x "${ENTRY_PREFIX}storage/framework/views/*.php" \
            -x "${ENTRY_PREFIX}storage/inertia-devtools/*" \
            -x "${ENTRY_PREFIX}storage/*.log" \
            -x "${ENTRY_PREFIX}storage/app/deploy-auth.json" \
            -x "${ENTRY_PREFIX}tests/*" \
            -x "${ENTRY_PREFIX}.git/*" \
            -x "*/.git/*" \
            -x "${ENTRY_PREFIX}bootstrap/cache/*.php" \
            -x "${ENTRY_PREFIX}.phpunit.result.cache" \
            -x "${ENTRY_PREFIX}.env" \
            -x "${ENTRY_PREFIX}.env.*" \
            -x "${ENTRY_PREFIX}public/build/*" \
            -x "${ENTRY_PREFIX}public/webapp/manifest.json" \
            -x "${ENTRY_PREFIX}public/storage" \
            -x "${ENTRY_PREFIX}public/storage/*"
        # Re-add placeholder .gitignore files so the storage/bootstrap
        # directory structure survives extraction, plus .env.example.
        for placeholder in \
            "${ENTRY_PREFIX}.env.example" \
            "${ENTRY_PREFIX}storage/logs/.gitignore" \
            "${ENTRY_PREFIX}storage/framework/cache/.gitignore" \
            "${ENTRY_PREFIX}storage/framework/cache/data/.gitignore" \
            "${ENTRY_PREFIX}storage/framework/cache/locks/.gitignore" \
            "${ENTRY_PREFIX}storage/framework/sessions/.gitignore" \
            "${ENTRY_PREFIX}storage/framework/testing/.gitignore" \
            "${ENTRY_PREFIX}storage/framework/views/.gitignore" \
            "${ENTRY_PREFIX}storage/inertia-devtools/.gitignore" \
            "${ENTRY_PREFIX}bootstrap/cache/.gitignore"
        do
            if [ -f "$placeholder" ]; then
                zip -q "$ZIP_PATH" "$placeholder"
            fi
        done
        # The chosen .env (real one, or .env.example shipped as .env) goes in
        # via a staging folder so server/.env itself is never created or
        # touched. --skip-env ships no .env at all.
        if [ "$SKIP_ENV" -eq 0 ]; then
            staging="$(mktemp -d)"
            mkdir -p "$staging/${ENTRY_PREFIX}"
            cp "$ENV_SOURCE" "$staging/${ENTRY_PREFIX}.env"
            (cd "$staging" && zip -q "$ZIP_PATH" "${ENTRY_PREFIX}.env")
            rm -rf "$staging"
        fi
        # Bootstrap auth hash, only when explicitly asked.
        if [ "$INCLUDE_BOOTSTRAP_AUTH" -eq 1 ]; then
            zip -q "$ZIP_PATH" "${ENTRY_PREFIX}storage/app/deploy-auth.json"
        fi
    )
}

zip_with_python() {
    local python_bin="$1"
    ENV_SOURCE="$ENV_SOURCE" SERVER_DIR="$SERVER_DIR" ZIP_PATH="$ZIP_PATH" \
    ENTRY_PREFIX="$ENTRY_PREFIX" SKIP_ENV="$SKIP_ENV" \
    INCLUDE_BOOTSTRAP_AUTH="$INCLUDE_BOOTSTRAP_AUTH" "$python_bin" - <<'PYEOF'
import os
import zipfile

server_dir = os.environ["SERVER_DIR"]
zip_path = os.environ["ZIP_PATH"]
env_source = os.environ["ENV_SOURCE"]
entry_prefix = os.environ["ENTRY_PREFIX"]  # "letsmarknow/" or "" with --flat
skip_env = os.environ["SKIP_ENV"] == "1"
include_bootstrap_auth = os.environ["INCLUDE_BOOTSTRAP_AUTH"] == "1"

EXCLUDED_DIRS = {"node_modules", ".git", "tests"}
# Directories whose contents are runtime artifacts; only .gitignore
# placeholders inside them are kept so the structure survives extraction.
ARTIFACT_DIRS = (
    "storage/logs/",
    "storage/framework/cache/",
    "storage/framework/sessions/",
    "storage/framework/testing/",
    "storage/inertia-devtools/",
)


def excluded(rel):
    parts = rel.split("/")
    if any(part in EXCLUDED_DIRS for part in parts[:-1]):
        return True
    name = parts[-1]
    if rel == ".env" or rel == "public/storage" or rel.startswith("public/storage/"):
        return True  # .env is added explicitly from the chosen source
    if rel == "public/build" or rel.startswith("public/build/"):
        return True  # stale Inertia assets; visitors get public/webapp instead
    if rel == "public/webapp/manifest.json":
        return True  # extension manifest must never ship in the web app
    if rel == "storage/app/deploy-auth.json":
        return True  # added explicitly only with --include-bootstrap-auth
    if rel.startswith(".env.") and rel != ".env.example":
        return True
    if rel == ".phpunit.result.cache":
        return True
    if rel.startswith("database/") and ".sqlite" in name:
        return True
    if rel.startswith("bootstrap/cache/") and name.endswith(".php"):
        return True
    if rel.startswith("storage/framework/views/") and name.endswith(".php"):
        return True
    if rel.startswith("storage/") and name.endswith(".log"):
        return True
    if any(rel.startswith(d) for d in ARTIFACT_DIRS) and name != ".gitignore":
        return True
    return False


count = 0
with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED) as zf:
    for dirpath, dirnames, filenames in os.walk(server_dir):
        dirnames[:] = [d for d in dirnames if d not in EXCLUDED_DIRS]
        for filename in filenames:
            full = os.path.join(dirpath, filename)
            rel = os.path.relpath(full, server_dir).replace(os.sep, "/")
            if excluded(rel) or os.path.islink(full):
                continue
            info = zipfile.ZipInfo(entry_prefix + rel)
            info.external_attr = (os.stat(full).st_mode & 0xFFFF) << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            with open(full, "rb") as fh:
                zf.writestr(info, fh.read())
            count += 1
    if not skip_env:
        zf.write(env_source, entry_prefix + ".env")
        count += 1
    if include_bootstrap_auth:
        zf.write(
            os.path.join(server_dir, "storage", "app", "deploy-auth.json"),
            entry_prefix + "storage/app/deploy-auth.json",
        )
        count += 1
print(count)
PYEOF
}

FILE_COUNT=""
if command -v zip >/dev/null 2>&1; then
    zip_with_zip_command
elif command -v python3 >/dev/null 2>&1; then
    echo "    (zip command not found; using python3 zipfile fallback)"
    FILE_COUNT="$(zip_with_python python3)"
elif command -v python >/dev/null 2>&1; then
    echo "    (zip command not found; using python zipfile fallback)"
    FILE_COUNT="$(zip_with_python python)"
else
    fail "neither the 'zip' command nor python3/python was found; cannot create the deploy zip."
fi

[ -f "$ZIP_PATH" ] || fail "zip creation did not produce $ZIP_PATH"
[ -z "$STAGE_DIR" ] || rm -rf "$STAGE_DIR"

ZIP_SIZE_BYTES="$(wc -c < "$ZIP_PATH" | tr -d ' ')"
if [ -z "$FILE_COUNT" ]; then
    # Count file entries only (zip also stores directory entries).
    if command -v python3 >/dev/null 2>&1; then
        FILE_COUNT="$(ZIP_PATH="$ZIP_PATH" python3 -c 'import os, zipfile; print(sum(1 for n in zipfile.ZipFile(os.environ["ZIP_PATH"]).namelist() if not n.endswith("/")))')"
    elif command -v unzip >/dev/null 2>&1; then
        FILE_COUNT="$(unzip -l "$ZIP_PATH" | tail -n 1 | awk '{print $2}') entries"
    else
        FILE_COUNT="unknown"
    fi
fi

echo "==> Done: $ZIP_NAME ($ZIP_SIZE_BYTES bytes, $FILE_COUNT files)"
echo ""
echo "Next steps (see server/README.md for the full cPanel guide):"
if [ "$FLAT" -eq 1 ]; then
    echo "  Flat zip: the app contents (app/, public/, vendor/, artisan) are"
    echo "  at the zip root, with no letsmarknow/ wrapper."
    if [ "$SKIP_ENV" -eq 1 ]; then
        echo "  1. This is the auto-deploy zip: it contains no .env, so the .env"
        echo "     already on the server stays untouched. Feed it to the"
        echo "     self-update endpoint (scripts/auto-deploy.sh does that), or"
        echo "     upload it in cPanel File Manager into the letsmarknow/"
        echo "     folder and extract it there. The endpoint preserves .env,"
        echo "     storage/ and SQLite, and extracts public/webapp/ over the"
        echo "     live one; stale hashed webapp assets may remain (the"
        echo "     endpoint cannot delete files) - harmless, the new"
        echo "     index.html references the new hashes."
    else
        echo "  1. Upload $ZIP_NAME in cPanel File Manager into the letsmarknow/"
        echo "     folder, then extract it there (document root: letsmarknow/public)."
    fi
    echo "  2. Open the site once: pending migrations run automatically on"
    echo "     the first request. No Terminal step needed."
else
    if [ "$SKIP_ENV" -eq 1 ]; then
        echo "  This zip contains no .env, so the letsmarknow/.env already on"
        echo "  cPanel stays untouched when you extract over it."
    fi
    echo "  1. Upload $ZIP_NAME in cPanel File Manager into your home folder"
    echo "     (the one that holds public_html), then extract it there."
    echo "     Unzipping creates one folder: letsmarknow/ with everything inside."
    echo "  2. Point the subdomain document root at letsmarknow/public."
    echo "  3. Open the site once: the SQLite database file is auto-created"
    echo "     and migrations run automatically on the first request."
    echo "     No MySQL creation, no .env editing, no Terminal step."
fi
echo "  Check https://letsmarknow.riseup-asia.co/ (redirects to the old web UI"
echo "  at /web/*) and /api/v1/health"
echo ""
echo "**********************************************************************"
if [ "$SKIP_ENV" -eq 1 ] && [ "$INCLUDE_BOOTSTRAP_AUTH" -eq 0 ]; then
    echo "NOTE: this zip contains no .env and no deploy-auth file, so it holds"
    echo "no production secrets. Still never commit it to git."
elif [ "$SKIP_ENV" -eq 1 ]; then
    echo "WARNING: DELETE THE ZIP after using it on cPanel, and delete your"
    echo "local copy when you no longer need it. It contains no .env, but it"
    echo "does contain ${ENTRY_PREFIX}storage/app/deploy-auth.json (bootstrap"
    echo "auth hash). Never share it, never commit it to git."
elif [ "$ENV_IS_EXAMPLE" -eq 1 ]; then
    echo "WARNING: this zip ships .env.example as ${ENTRY_PREFIX}.env - a"
    echo "placeholder with no production secrets, and NOT production-ready."
    echo "Rebuild with plain ./deploy-cpanel.sh for an automated .env instead."
    echo "Delete the zip after extracting it; never commit it to git."
    if [ "$INCLUDE_BOOTSTRAP_AUTH" -eq 1 ]; then
        echo "It also contains ${ENTRY_PREFIX}storage/app/deploy-auth.json"
        echo "(bootstrap auth hash): never share it."
    fi
else
    echo "WARNING: DELETE THE ZIP after uploading/extracting it on cPanel, and"
    echo "delete your local copy when you no longer need it. The zip contains"
    echo "${ENTRY_PREFIX}.env with production secrets (APP_KEY)."
    if [ "$INCLUDE_BOOTSTRAP_AUTH" -eq 1 ]; then
        echo "It also contains ${ENTRY_PREFIX}storage/app/deploy-auth.json"
        echo "(bootstrap auth hash)."
    fi
    echo "Never share it, never commit it to git."
fi
echo "**********************************************************************"
