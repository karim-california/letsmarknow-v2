#!/usr/bin/env bash
# 1-command self-update deploy script (bypasses cPanel login after initial bootstrap).
# Builds a FLAT zip (app contents at zip root) via deploy-cpanel.sh
# --flat --skip-env, which also builds the old web UI (root
# VITE_API_URL=/api/v1 npm run build:web, dist/web copied into
# server/public/webapp/), so the flat zip includes public/webapp/**.
# The endpoint extracts it over the letsmarknow/ folder on cPanel
# (document root letsmarknow/public), preserving .env, storage/ and any
# SQLite database. Webapp files extract over public/webapp/; stale hashed
# assets from older builds may remain because the endpoint cannot delete
# files - acceptable, the new index.html references the new hashes.
# Reads LMN_DEPLOY_TOKEN from .env.local (gitignored, auto-written by
# deploy-cpanel on first build), then .env, or the LMN_DEPLOY_TOKEN
# environment variable. Root .env is tracked in this repo: never put
# the token there.
set -euo pipefail

SKIP_BUILD=0
VERIFY_ONLY=0
DRY_RUN=0
for arg in "$@"; do
  case "$arg" in
    --skip-build) SKIP_BUILD=1 ;;
    --verify-only) VERIFY_ONLY=1 ;;
    --dry-run) DRY_RUN=1 ;;
    -h|--help)
      echo "Usage: $0 [--verify-only] [--dry-run] [--skip-build]"
      exit 0
      ;;
    *)
      echo "Unknown argument: $arg" >&2
      echo "Usage: $0 [--verify-only] [--dry-run] [--skip-build]" >&2
      exit 2
      ;;
  esac
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(dirname "$SCRIPT_DIR")"
ZIP_PATH="$ROOT/letsmarknow-deploy.zip"
ENV_PATHS=("$ROOT/.env.local" "$ROOT/.env")

trim() {
  local value="$1"
  value="${value#"${value%%[![:space:]]*}"}"
  value="${value%"${value##*[![:space:]]}"}"
  printf '%s' "$value"
}

DOTENV_TOKEN=""
DOTENV_URL=""
for ENV_PATH in "${ENV_PATHS[@]}"; do
  [ -f "$ENV_PATH" ] || continue
  while IFS= read -r raw_line || [ -n "$raw_line" ]; do
    line="$(trim "$raw_line")"
    case "$line" in
      ''|'#'*) continue ;;
      *=*) ;;
      *) continue ;;
    esac
    key="$(trim "${line%%=*}")"
    value="$(trim "${line#*=}")"
    value="${value#\"}"
    value="${value%\"}"
    value="${value#\'}"
    value="${value%\'}"
    case "$key" in
      LMN_DEPLOY_TOKEN) [ -n "$DOTENV_TOKEN" ] || DOTENV_TOKEN="$value" ;;
      LMN_DEPLOY_URL) [ -n "$DOTENV_URL" ] || DOTENV_URL="$value" ;;
    esac
  done < "$ENV_PATH"
done

TOKEN="${LMN_DEPLOY_TOKEN:-$DOTENV_TOKEN}"
BASE_URL="${LMN_DEPLOY_URL:-$DOTENV_URL}"
if [ -z "$BASE_URL" ]; then
  BASE_URL="https://letsmarknow.riseup-asia.co"
fi
if [ -z "$TOKEN" ]; then
  echo "Missing LMN_DEPLOY_TOKEN in .env.local/.env or environment. Run ./deploy-cpanel.sh once to auto-generate it." >&2
  exit 1
fi

ENDPOINT="${BASE_URL%/}/api/v1/system/self-update"

if [ "$VERIFY_ONLY" -eq 1 ]; then
  if [ "$DRY_RUN" -eq 1 ]; then
    echo "[DRY-RUN] GET $ENDPOINT"
    exit 0
  fi
  curl -sS -f -H "Authorization: Bearer $TOKEN" "$ENDPOINT"
  exit $?
fi

if [ "$SKIP_BUILD" -ne 1 ]; then
  echo "[1/2] Building flat letsmarknow-deploy.zip (includes old web UI in public/webapp)..."
  (cd "$ROOT" && "$SCRIPT_DIR/../deploy-cpanel.sh" --flat --skip-env --output letsmarknow-deploy.zip)
fi

if [ ! -f "$ZIP_PATH" ]; then
  echo "Missing zip package: $ZIP_PATH" >&2
  exit 1
fi

if [ "$DRY_RUN" -eq 1 ]; then
  echo "[DRY-RUN] POST $ENDPOINT with $ZIP_PATH"
  exit 0
fi

echo "[2/2] Uploading self-update to $ENDPOINT..."
curl -sS -f -X POST -H "Authorization: Bearer $TOKEN" -F "package=@$ZIP_PATH" "$ENDPOINT"
