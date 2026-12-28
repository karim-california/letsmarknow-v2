#!/usr/bin/env bash
# Build a cPanel deploy zip for the LetsMarkNow Laravel + Inertia server.
#
# Usage:
#   ./deploy-cpanel.sh                      # composer install --no-dev + npm build + zip
#   ./deploy-cpanel.sh --skip-build         # zip only (vendor/ and public/build must exist)
#   ./deploy-cpanel.sh --allow-example-env  # if server/.env is missing, ship .env.example as .env
#
# Output: letsmarknow-cpanel-<DD-MMM-YY>.zip in the repo root, containing server/
# (with vendor/, public/build/ and .env). Extract it in the folder that holds
# server/ on cPanel; the subdomain document root is server/public.
#
# Excluded: node_modules, database/*.sqlite*, storage logs/cache/sessions
# (plus compiled views, testing and inertia-devtools artifacts), tests, .git,
# bootstrap/cache/*.php, .phpunit.result.cache, .env.* backups (except
# .env.example), and the public/storage symlink (recreate with
# "php artisan storage:link" on the server if ever needed).
set -euo pipefail

SKIP_BUILD=0
ALLOW_EXAMPLE_ENV=0

for arg in "$@"; do
    case "$arg" in
        --skip-build) SKIP_BUILD=1 ;;
        --allow-example-env) ALLOW_EXAMPLE_ENV=1 ;;
        -h|--help)
            sed -n '2,20p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            echo "ERROR: unknown argument: $arg" >&2
            echo "Usage: $0 [--skip-build] [--allow-example-env]" >&2
            exit 2
            ;;
    esac
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SERVER_DIR="$SCRIPT_DIR/server"
DATE_TAG="$(date +%d-%b-%y)"
ZIP_NAME="letsmarknow-cpanel-${DATE_TAG}.zip"
ZIP_PATH="$SCRIPT_DIR/$ZIP_NAME"

fail() {
    echo "ERROR: $*" >&2
    exit 1
}

[ -d "$SERVER_DIR" ] || fail "server/ folder not found at $SERVER_DIR"
[ -f "$SERVER_DIR/composer.json" ] || fail "server/composer.json not found - is this the letsmarknow-v2 repo root?"
[ -f "$SERVER_DIR/package.json" ] || fail "server/package.json not found - is this the letsmarknow-v2 repo root?"

# --- Decide which .env goes into the zip -----------------------------------
ENV_SOURCE=""
ENV_IS_EXAMPLE=0
if [ -f "$SERVER_DIR/.env" ]; then
    ENV_SOURCE="$SERVER_DIR/.env"
elif [ "$ALLOW_EXAMPLE_ENV" -eq 1 ]; then
    [ -f "$SERVER_DIR/.env.example" ] || fail "server/.env is missing and server/.env.example does not exist either."
    ENV_SOURCE="$SERVER_DIR/.env.example"
    ENV_IS_EXAMPLE=1
    echo "WARNING: server/.env is missing; shipping server/.env.example as server/.env (--allow-example-env)."
    echo "         That file is NOT production-ready: set APP_KEY, APP_URL and the MySQL"
    echo "         DB_* values in .env on cPanel before running migrations."
else
    fail "server/.env is missing. Create a production-ready server/.env first (see server/README.md), or re-run with --allow-example-env to ship .env.example as a placeholder."
fi

# Sanity-warn (never fail) if a real .env does not look production-ready.
# Only non-secret keys are inspected, and their values are never printed.
if [ "$ENV_IS_EXAMPLE" -eq 0 ]; then
    env_value() {
        # Print the value of KEY=... from server/.env, or nothing.
        awk -F= -v key="$1" '$1 == key { sub(/^[^=]*=/, ""); print; exit }' "$SERVER_DIR/.env" | tr -d '\r'
    }
    [ "$(env_value APP_ENV)" = "production" ] || echo "WARNING: server/.env APP_ENV is not 'production'."
    [ "$(env_value APP_DEBUG)" = "false" ] || echo "WARNING: server/.env APP_DEBUG is not 'false'."
    [ "$(env_value DB_CONNECTION)" = "mysql" ] || echo "WARNING: server/.env DB_CONNECTION is not 'mysql' (cPanel uses MySQL)."
fi

# --- Build ------------------------------------------------------------------
if [ "$SKIP_BUILD" -eq 0 ]; then
    echo "==> composer install --no-dev (in server/)"
    (cd "$SERVER_DIR" && composer install --no-dev --optimize-autoloader --no-interaction)
    echo "==> npm build (in server/)"
    if [ -f "$SERVER_DIR/package-lock.json" ]; then
        (cd "$SERVER_DIR" && npm ci && npm run build)
    else
        (cd "$SERVER_DIR" && npm install && npm run build)
    fi
else
    echo "==> --skip-build: not running composer install or npm build"
fi

[ -f "$SERVER_DIR/vendor/autoload.php" ] || fail "server/vendor/autoload.php is missing. Run without --skip-build so composer install --no-dev runs first."
[ -f "$SERVER_DIR/public/build/manifest.json" ] || fail "server/public/build/manifest.json is missing. Run without --skip-build so the frontend assets are built first."

# --- Zip --------------------------------------------------------------------
rm -f "$ZIP_PATH"
echo "==> Creating $ZIP_NAME"

zip_with_zip_command() {
    (
        cd "$SCRIPT_DIR"
        zip -q -r "$ZIP_PATH" server \
            -x "server/node_modules/*" \
            -x "*/node_modules/*" \
            -x "server/database/*.sqlite*" \
            -x "server/storage/logs/*" \
            -x "server/storage/framework/cache/*" \
            -x "server/storage/framework/sessions/*" \
            -x "server/storage/framework/testing/*" \
            -x "server/storage/framework/views/*.php" \
            -x "server/storage/inertia-devtools/*" \
            -x "server/storage/*.log" \
            -x "server/tests/*" \
            -x "server/.git/*" \
            -x "*/.git/*" \
            -x "server/bootstrap/cache/*.php" \
            -x "server/.phpunit.result.cache" \
            -x "server/.env.*" \
            -x "server/public/storage" \
            -x "server/public/storage/*"
        # Re-add placeholder .gitignore files so the storage/bootstrap
        # directory structure survives extraction, plus .env.example.
        for placeholder in \
            server/.env.example \
            server/storage/logs/.gitignore \
            server/storage/framework/cache/.gitignore \
            server/storage/framework/cache/data/.gitignore \
            server/storage/framework/cache/locks/.gitignore \
            server/storage/framework/sessions/.gitignore \
            server/storage/framework/testing/.gitignore \
            server/storage/framework/views/.gitignore \
            server/storage/inertia-devtools/.gitignore \
            server/bootstrap/cache/.gitignore
        do
            if [ -f "$placeholder" ]; then
                zip -q "$ZIP_PATH" "$placeholder"
            fi
        done
        # If .env comes from .env.example, inject it as server/.env via a
        # staging folder so the real server/.env is never created or touched.
        if [ "$ENV_IS_EXAMPLE" -eq 1 ]; then
            staging="$(mktemp -d)"
            mkdir -p "$staging/server"
            cp "$ENV_SOURCE" "$staging/server/.env"
            (cd "$staging" && zip -q "$ZIP_PATH" "server/.env")
            rm -rf "$staging"
        fi
    )
}

zip_with_python() {
    local python_bin="$1"
    ENV_SOURCE="$ENV_SOURCE" SERVER_DIR="$SERVER_DIR" ZIP_PATH="$ZIP_PATH" "$python_bin" - <<'PYEOF'
import os
import zipfile

server_dir = os.environ["SERVER_DIR"]
zip_path = os.environ["ZIP_PATH"]
env_source = os.environ["ENV_SOURCE"]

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
            info = zipfile.ZipInfo("server/" + rel)
            info.external_attr = (os.stat(full).st_mode & 0xFFFF) << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            with open(full, "rb") as fh:
                zf.writestr(info, fh.read())
            count += 1
    zf.write(env_source, "server/.env")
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
echo "  1. Upload $ZIP_NAME in cPanel File Manager into the folder that holds server/, then extract it there."
echo "  2. Run migrations in cPanel Terminal:  cd server && php artisan migrate --force"
echo "  3. Check https://letsmarknow.riseup-asia.co/ and /api/v1/health"
echo ""
echo "**********************************************************************"
echo "WARNING: DELETE THE ZIP after uploading/extracting it on cPanel, and"
echo "delete your local copy when you no longer need it. The zip contains"
echo "server/.env with production secrets (APP_KEY, database password)."
echo "Never share it, never commit it to git."
echo "**********************************************************************"
