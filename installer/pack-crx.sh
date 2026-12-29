#!/usr/bin/env bash
# Pack the built extension into a signed .crx for enterprise policy hosting.
#
# Usage:
#   npm run build:extension
#   ./installer/pack-crx.sh [extension-dir] [output.crx]
#
# The private key is stored OUTSIDE the repo at
# ~/.letsmarknow/extension.pem (override with LMN_CRX_KEY). It is created
# by Chrome on first pack. NEVER commit or upload the .pem.
# Upload the resulting .crx to the server folder
# letsmarknow/public/extension/letsmarknow-extension.crx and bump the
# version in server/public/extension/updates.xml to match.
set -euo pipefail

EXT_DIR="${1:-dist/extension}"
OUT="${2:-letsmarknow-extension.crx}"
KEY="${LMN_CRX_KEY:-${HOME}/.letsmarknow/extension.pem}"

if [ ! -f "${EXT_DIR}/manifest.json" ]; then
  echo "ERROR: ${EXT_DIR}/manifest.json not found. Run: npm run build:extension" >&2
  exit 1
fi

CHROME=""
for cmd in google-chrome google-chrome-stable chromium chromium-browser brave-browser microsoft-edge; do
  if command -v "$cmd" >/dev/null 2>&1; then CHROME="$cmd"; break; fi
done
if [ -z "$CHROME" ] && [ -x "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" ]; then
  CHROME="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
fi
if [ -z "$CHROME" ]; then
  echo "ERROR: Chrome/Chromium not found; it is needed to pack the .crx." >&2
  exit 1
fi

mkdir -p "$(dirname "$KEY")"
EXT_ABS="$(cd "$EXT_DIR" && pwd)"
if [ -f "$KEY" ]; then
  "$CHROME" --pack-extension="$EXT_ABS" --pack-extension-key="$KEY"
else
  echo "No key yet: Chrome will create one next to the extension folder."
  "$CHROME" --pack-extension="$EXT_ABS"
  GENERATED="$(dirname "$EXT_ABS")/$(basename "$EXT_ABS").pem"
  if [ -f "$GENERATED" ]; then
    mv "$GENERATED" "$KEY"
    chmod 600 "$KEY"
    echo "Private key saved OUTSIDE repo: $KEY (never commit/upload it)"
  fi
fi

GENERATED_CRX="$(dirname "$EXT_ABS")/$(basename "$EXT_ABS").crx"
if [ ! -f "$GENERATED_CRX" ]; then
  echo "ERROR: .crx was not created." >&2
  exit 1
fi
mv "$GENERATED_CRX" "$OUT"
echo "Created: $OUT"
echo "Upload it to letsmarknow/public/extension/letsmarknow-extension.crx"
echo "and bump version in server/public/extension/updates.xml."
