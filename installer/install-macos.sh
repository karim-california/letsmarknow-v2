#!/usr/bin/env bash
# LetsMarkNow extension installer for macOS.
#
# Downloads the latest extension zip from GitHub Releases, extracts it to
# ~/Library/Application Support/LetsMarkNow/extension, copies that folder
# path to the clipboard, and opens the browser extensions page.
#
# Chrome does not allow silent installation of extensions that are not on
# the Chrome Web Store for normal users, so the last step is 3 clicks:
#   1. Turn on "Developer mode" (top right)
#   2. Click "Load unpacked"
#   3. Paste / select the folder path this script copied
#      (in the file picker press Cmd+Shift+G, paste the path, Enter)
#
# Usage:
#   curl -fsSL https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-macos.sh | bash
#   ./install-macos.sh [--browser chrome|chromium|edge|brave] [--zip FILE] [--no-open] [--policy]
#
# --policy writes an enterprise ExtensionInstallForcelist managed
# preference instead. It needs sudo, a hosted update manifest
# (updates.xml + .crx), and may be ignored on unmanaged consumer Chrome.
# See installer/README.md.
set -euo pipefail

REPO="karim-california/letsmarknow-v2"
ASSET="letsmarknow-extension.zip"
DOWNLOAD_URL="https://github.com/${REPO}/releases/latest/download/${ASSET}"
EXTENSION_ID="pnfhjpjocddcolcnlginjoblglphhgpm"
UPDATE_URL="https://letsmarknow.riseup-asia.co/extension/updates.xml"
INSTALL_DIR="${HOME}/Library/Application Support/LetsMarkNow/extension"
BROWSER=""
ZIP_FILE=""
OPEN_BROWSER=1
POLICY=0

while [ $# -gt 0 ]; do
  case "$1" in
    --browser) BROWSER="${2:-}"; shift 2 ;;
    --zip) ZIP_FILE="${2:-}"; shift 2 ;;
    --no-open) OPEN_BROWSER=0; shift ;;
    --policy) POLICY=1; shift ;;
    -h|--help) sed -n '2,27p' "$0" 2>/dev/null || true; exit 0 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done

say() { printf '%s\n' "$*"; }

app_name() {
  case "$1" in
    chrome) echo "Google Chrome" ;;
    chromium) echo "Chromium" ;;
    edge) echo "Microsoft Edge" ;;
    brave) echo "Brave Browser" ;;
  esac
}

detect_browser() {
  if [ -n "$BROWSER" ]; then echo "$BROWSER"; return; fi
  local name
  for name in chrome chromium edge brave; do
    if [ -d "/Applications/$(app_name "$name").app" ] || [ -d "${HOME}/Applications/$(app_name "$name").app" ]; then
      echo "$name"; return
    fi
  done
  echo ""
}

extensions_url() {
  case "$1" in
    edge) echo "edge://extensions" ;;
    brave) echo "brave://extensions" ;;
    *) echo "chrome://extensions" ;;
  esac
}

download_zip() {
  local dest="$1"
  local token="${GITHUB_TOKEN:-${GH_TOKEN:-}}"
  if [ -n "$token" ]; then
    curl -fL -H "Authorization: Bearer ${token}" -o "$dest" "$DOWNLOAD_URL"
  else
    curl -fL -o "$dest" "$DOWNLOAD_URL"
  fi
}

write_policy() {
  local browser="$1" domain plist
  case "$browser" in
    chrome) domain="com.google.Chrome" ;;
    chromium) domain="org.chromium.Chromium" ;;
    edge) domain="com.microsoft.Edge" ;;
    brave) domain="com.brave.Browser" ;;
    *) say "ERROR: --policy needs a detected browser (chrome, chromium, edge, brave)." >&2; exit 1 ;;
  esac
  plist="/Library/Managed Preferences/${domain}.plist"
  say "Writing enterprise policy to ${plist} (sudo required)..."
  sudo mkdir -p "/Library/Managed Preferences"
  sudo /usr/libexec/PlistBuddy -c "Add :ExtensionInstallForcelist array" "$plist" 2>/dev/null || true
  sudo /usr/libexec/PlistBuddy -c "Add :ExtensionInstallForcelist:0 string ${EXTENSION_ID};${UPDATE_URL}" "$plist" 2>/dev/null \
    || sudo /usr/libexec/PlistBuddy -c "Set :ExtensionInstallForcelist:0 ${EXTENSION_ID};${UPDATE_URL}" "$plist"
  say "Policy written. It only takes effect if ${UPDATE_URL} hosts a valid"
  say "update manifest + .crx, and unmanaged consumer Chrome may ignore it."
  say "Restart the browser and check chrome://policy."
}

main() {
  local browser
  browser="$(detect_browser)"
  if [ -z "$browser" ]; then
    say "No Chrome/Chromium/Edge/Brave found in /Applications. Install one first, or pass --browser."
  else
    say "Browser detected: $(app_name "$browser")"
  fi

  if [ "$POLICY" -eq 1 ]; then
    write_policy "$browser"
    exit 0
  fi

  TMP_ZIP="$(mktemp -t letsmarknow-extension.XXXXXX.zip)"
  trap 'rm -f "$TMP_ZIP"' EXIT
  if [ -n "$ZIP_FILE" ]; then
    say "Using local zip: ${ZIP_FILE}"
    cp "$ZIP_FILE" "$TMP_ZIP"
  else
    say "Downloading ${DOWNLOAD_URL}"
    if ! download_zip "$TMP_ZIP"; then
      say "" >&2
      say "Download failed. If the GitHub repo is private, set GITHUB_TOKEN first:" >&2
      say "  GITHUB_TOKEN=<token> bash install-macos.sh" >&2
      say "Or build from source:" >&2
      say "  git clone https://github.com/${REPO}.git && cd letsmarknow-v2" >&2
      say "  npm ci && npm run build:extension" >&2
      say "  then load the dist/extension folder as unpacked." >&2
      exit 1
    fi
  fi

  mkdir -p "$(dirname "$INSTALL_DIR")"
  rm -rf "${INSTALL_DIR}.old"
  if [ -d "$INSTALL_DIR" ]; then mv "$INSTALL_DIR" "${INSTALL_DIR}.old"; fi
  mkdir -p "$INSTALL_DIR"
  unzip -q -o "$TMP_ZIP" -d "$INSTALL_DIR"
  if [ ! -f "${INSTALL_DIR}/manifest.json" ]; then
    local inner inner_dir
    inner="$(find "$INSTALL_DIR" -maxdepth 2 -name manifest.json | head -n 1)"
    if [ -n "$inner" ]; then
      inner_dir="$(dirname "$inner")"
      cp -R "${inner_dir}/." "$INSTALL_DIR/"
    fi
  fi
  if [ ! -f "${INSTALL_DIR}/manifest.json" ]; then
    say "ERROR: manifest.json not found after extract in ${INSTALL_DIR}" >&2; exit 1
  fi
  rm -rf "${INSTALL_DIR}.old"

  say ""
  say "LetsMarkNow extension extracted to:"
  say "  ${INSTALL_DIR}"
  if printf '%s' "$INSTALL_DIR" | pbcopy 2>/dev/null; then
    say "Folder path copied to clipboard."
  fi
  say ""
  say "Chrome blocks silent install of non-Web-Store extensions, so finish with 3 clicks:"
  say "  1. Turn on Developer mode (top right of the extensions page)"
  say "  2. Click Load unpacked"
  say "  3. Press Cmd+Shift+G, paste the copied path, Enter, then Open"
  say "Already installed before? Click the reload icon on the LetsMarkNow card instead."
  say "Web app: https://letsmarknow.riseup-asia.co/web/app"

  if [ "$OPEN_BROWSER" -eq 1 ] && [ -n "$browser" ]; then
    local url
    url="$(extensions_url "$browser")"
    say "Opening ${url} ..."
    open -a "$(app_name "$browser")" "$url" || true
  fi
}

main "$@"
