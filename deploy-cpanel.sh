#!/usr/bin/env bash
# Build a cPanel deploy zip for the LetsMarkNow Laravel + Inertia server.
#
# Usage:
#   ./deploy-cpanel.sh                      # composer install --no-dev + npm build + zip
#   ./deploy-cpanel.sh --skip-build         # zip only (vendor/ and public/build must exist)
#   ./deploy-cpanel.sh --allow-example-env  # if server/.env is missing, ship .env.example as .env
#   ./deploy-cpanel.sh --flat               # server contents at zip root (app/, public/,
#                                           # vendor/, artisan, version.json, ...), no server/ prefix
#   ./deploy-cpanel.sh --skip-env           # no .env in the zip at all (auto-deploy;
#                                           # the .env already on the server stays untouched)
#   ./deploy-cpanel.sh --include-bootstrap-auth
#                                           # also ship storage/app/deploy-auth.json
#                                           # (hash only; fails if that file is missing)
#   ./deploy-cpanel.sh --output <name-or-path>
#                                           # zip filename (repo root) or path override
#
# Default output: letsmarknow-cpanel-<DD-MMM-YY>.zip in the repo root.
# Unzipping it creates ONE folder, letsmarknow/, holding the complete app
# (app/, public/, vendor/, artisan, .env, database/migrations, version.json,
# public/build). Upload it to your cPanel home folder, extract it there,
# and point the subdomain document root at letsmarknow/public. Pending
# migrations run automatically on the first request - no Terminal step.
# With --flat, the app contents sit at the zip root for the self-update
# endpoint, which extracts them over the letsmarknow/ folder on the server.
# The auto-deploy combination is: --flat --skip-env
#
# Excluded: node_modules, database/*.sqlite*, storage logs/cache/sessions
# (plus compiled views, testing and inertia-devtools artifacts), tests, .git,
# bootstrap/cache/*.php, .phpunit.result.cache, .env.* backups (except
# .env.example), storage/app/deploy-auth.json (unless
# --include-bootstrap-auth), and the public/storage symlink (recreate with
# "php artisan storage:link" on the server if ever needed).
set -euo pipefail

SKIP_BUILD=0
ALLOW_EXAMPLE_ENV=0
FLAT=0
INCLUDE_BOOTSTRAP_AUTH=0
SKIP_ENV=0
OUTPUT=""

while [ $# -gt 0 ]; do
    case "$1" in
        --skip-build) SKIP_BUILD=1 ;;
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
            echo "Usage: $0 [--skip-build] [--allow-example-env] [--flat] [--skip-env] [--include-bootstrap-auth] [--output <name-or-path>]" >&2
            exit 2
            ;;
    esac
    shift
done

if [ "$SKIP_ENV" -eq 1 ] && [ "$ALLOW_EXAMPLE_ENV" -eq 1 ]; then
    echo "ERROR: --skip-env and --allow-example-env cannot be combined." >&2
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
[ -f "$SERVER_DIR/package.json" ] || fail "server/package.json not found - is this the letsmarknow-v2 repo root?"

# --- Bootstrap auth (only when explicitly asked) ---------------------------
# storage/app/deploy-auth.json holds a hash only, never a plain token. It is
# excluded from every zip unless --include-bootstrap-auth is passed.
if [ "$INCLUDE_BOOTSTRAP_AUTH" -eq 1 ] && [ ! -f "$DEPLOY_AUTH_PATH" ]; then
    fail "--include-bootstrap-auth was passed but server/storage/app/deploy-auth.json is missing. Create it first (hash only), or drop the flag."
fi

# --- Decide which .env goes into the zip -----------------------------------
ENV_SOURCE=""
ENV_IS_EXAMPLE=0
if [ "$SKIP_ENV" -eq 1 ]; then
    echo "==> --skip-env: no .env will be put in the zip (auto-deploy; the .env already on the server stays untouched)"
elif [ -f "$SERVER_DIR/.env" ]; then
    ENV_SOURCE="$SERVER_DIR/.env"
elif [ "$ALLOW_EXAMPLE_ENV" -eq 1 ]; then
    [ -f "$SERVER_DIR/.env.example" ] || fail "server/.env is missing and server/.env.example does not exist either."
    ENV_SOURCE="$SERVER_DIR/.env.example"
    ENV_IS_EXAMPLE=1
    echo "WARNING: server/.env is missing; shipping server/.env.example as ${ENTRY_PREFIX}.env (--allow-example-env)."
    echo "         That file is NOT production-ready: set APP_KEY, APP_URL and the MySQL"
    echo "         DB_* values in letsmarknow/.env on cPanel, then open the site."
else
    fail "server/.env is missing. Create a production-ready server/.env first (see server/README.md), or re-run with --allow-example-env to ship .env.example as a placeholder."
fi

# Sanity-warn (never fail) if a real .env does not look production-ready.
# Only non-secret keys are inspected, and their values are never printed.
if [ "$SKIP_ENV" -eq 0 ] && [ "$ENV_IS_EXAMPLE" -eq 0 ]; then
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
        echo "     folder and extract it there."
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
    echo "  3. Open the site once: pending migrations run automatically on"
    echo "     the first request. No Terminal step needed."
fi
echo "  Check https://letsmarknow.riseup-asia.co/ and /api/v1/health"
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
    echo "Set APP_KEY, APP_URL and the MySQL DB_* values on cPanel before"
    echo "opening the site. Delete the zip after extracting it; never"
    echo "commit it to git."
    if [ "$INCLUDE_BOOTSTRAP_AUTH" -eq 1 ]; then
        echo "It also contains ${ENTRY_PREFIX}storage/app/deploy-auth.json"
        echo "(bootstrap auth hash): never share it."
    fi
else
    echo "WARNING: DELETE THE ZIP after uploading/extracting it on cPanel, and"
    echo "delete your local copy when you no longer need it. The zip contains"
    echo "${ENTRY_PREFIX}.env with production secrets (APP_KEY, database password)."
    if [ "$INCLUDE_BOOTSTRAP_AUTH" -eq 1 ]; then
        echo "It also contains ${ENTRY_PREFIX}storage/app/deploy-auth.json"
        echo "(bootstrap auth hash)."
    fi
    echo "Never share it, never commit it to git."
fi
echo "**********************************************************************"
