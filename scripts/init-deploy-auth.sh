#!/usr/bin/env bash
# Generates a 256-bit deploy token for the protected self-update endpoint.
# Writes server/storage/app/deploy-auth.json (server-side SHA-256 hash only)
# and prints the plaintext token to set as LMN_DEPLOY_TOKEN in the local .env.
set -euo pipefail

FORCE=0
for arg in "$@"; do
  case "$arg" in
    --force) FORCE=1 ;;
    -h|--help)
      echo "Usage: $0 [--force]"
      exit 0
      ;;
    *)
      echo "Unknown argument: $arg" >&2
      echo "Usage: $0 [--force]" >&2
      exit 2
      ;;
  esac
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(dirname "$SCRIPT_DIR")"
AUTH_PATH="$ROOT/server/storage/app/deploy-auth.json"

if [ "$FORCE" -ne 1 ] && [ -f "$AUTH_PATH" ]; then
  echo "server/storage/app/deploy-auth.json already exists. Pass --force to rotate the token." >&2
  exit 1
fi

if command -v openssl >/dev/null 2>&1; then
  TOKEN="$(openssl rand -hex 32)"
else
  TOKEN="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
fi

if command -v sha256sum >/dev/null 2>&1; then
  TOKEN_HASH="$(printf '%s' "$TOKEN" | sha256sum | cut -d' ' -f1)"
elif command -v shasum >/dev/null 2>&1; then
  TOKEN_HASH="$(printf '%s' "$TOKEN" | shasum -a 256 | cut -d' ' -f1)"
else
  TOKEN_HASH="$(printf '%s' "$TOKEN" | openssl dgst -sha256 | sed 's/^.*= //')"
fi

CREATED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

mkdir -p "$(dirname "$AUTH_PATH")"
printf '{\n    "token_sha256": "%s",\n    "created_at": "%s"\n}\n' \
  "$TOKEN_HASH" "$CREATED_AT" > "$AUTH_PATH"

echo "Server hash written to: server/storage/app/deploy-auth.json"
echo ""
echo "Add this line to your .env file (gitignored):"
echo "  LMN_DEPLOY_TOKEN=$TOKEN"
