#!/usr/bin/env bash
# LetsMarkNow extension installer for Ubuntu / Linux.
#
# Downloads the latest extension zip from GitHub Releases, extracts it to
# ~/.local/share/letsmarknow/extension, copies that folder path to the
# clipboard, and opens the browser extensions page.
#
# Chrome does not allow silent installation of extensions that are not on
# the Chrome Web Store for normal users, so the last step is 3 clicks:
#   1. Turn on "Developer mode" (top right)
#   2. Click "Load unpacked"
#   3. Paste / select the folder path this script copied
#
# Usage:
#   curl -fsSL https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-linux.sh | bash
#   ./install-linux.sh [--browser chrome|chromium|edge|brave] [--zip FILE] [--no-open] [--policy]
#
# --policy writes an enterprise ExtensionInstallForcelist policy instead.
# It needs sudo, a hosted update manifest (updates.xml + .crx), and may be
# ignored on unmanaged consumer Chrome. See installer/README.md.
set -euo pipefail

REPO="karim-california/letsmarknow-v2"
ASSET="letsmarknow-extension.zip"
DOWNLOAD_URL="https://github.com/${REPO}/releases/latest/download/${ASSET}"
EXTENSION_ID="pnfhjpjocddcolcnlginjoblglphhgpm"
UPDATE_URL="https://letsmarknow.riseup-asia.co/extension/updates.xml"
INSTALL_DIR="${HOME}/.local/share/letsmarknow/extension"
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
    -h|--help) sed -n '2,25p' "$0" 2>/dev/null || true; exit 0 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done

say() { printf '%s\n' "$*"; }

detect_browser() {
  if [ -n "$BROWSER" ]; then echo "$BROWSER"; return; fi
  local name cmd
  for name in chrome chromium edge brave; do
    case "$name" in
      chrome) cmd="google-chrome" ;;
      chromium) cmd="chromium" ;;
      edge) cmd="microsoft-edge" ;;
      brave) cmd="brave-browser" ;;
    esac
    if command -v "$cmd" >/dev/null 2>&1 || command -v "${cmd}-stable" >/dev/null 2>&1; then
      echo "$name"; return
    fi
  done
  echo ""
}

browser_cmd() {
  case "$1" in
    chrome) command -v google-chrome || command -v google-chrome-stable || true ;;
    chromium) command -v chromium || command -v chromium-browser || true ;;
    edge) command -v microsoft-edge || command -v microsoft-edge-stable || true ;;
    brave) command -v brave-browser || command -v brave || true ;;
  esac
}

extensions_url() {
  case "$1" in
    edge) echo "edge://extensions" ;;
    brave) echo "brave://extensions" ;;
    *) echo "chrome://extensions" ;;
  esac
}

copy_clipboard() {
  if command -v wl-copy >/dev/null 2>&1; then printf '%s' "$1" | wl-copy 2>/dev/null && return 0; fi
  if command -v xclip >/dev/null 2>&1; then printf '%s' "$1" | xclip -selection clipboard 2>/dev/null && return 0; fi
  if command -v xsel >/dev/null 2>&1; then printf '%s' "$1" | xsel --clipboard --input 2>/dev/null && return 0; fi
  return 1
}

download_zip() {
  local dest="$1"
  local token="${GITHUB_TOKEN:-${GH_TOKEN:-}}"
  if command -v curl >/dev/null 2>&1; then
    if [ -n "$token" ]; then
      curl -fL -H "Authorization: Bearer ${token}" -o "$dest" "$DOWNLOAD_URL"
    else
      curl -fL -o "$dest" "$DOWNLOAD_URL"
    fi
  elif command -v wget >/dev/null 2>&1; then
    if [ -n "$token" ]; then
      wget --header="Authorization: Bearer ${token}" -O "$dest" "$DOWNLOAD_URL"
    else
      wget -O "$dest" "$DOWNLOAD_URL"
    fi
  else
    say "ERROR: curl or wget is required." >&2; exit 1
  fi
}

write_policy() {
  local browser="$1" dir
  case "$browser" in
    chrome) dir="/etc/opt/chrome/policies/managed" ;;
    chromium) dir="/etc/chromium/policies/managed" ;;
    edge) dir="/etc/opt/edge/policies/managed" ;;
    brave) dir="/etc/brave/policies/managed" ;;
    *) say "ERROR: --policy needs a detected browser (chrome, chromium, edge, brave)." >&2; exit 1 ;;
  esac
  say "Writing enterprise policy to ${dir}/letsmarknow.json (sudo required)..."
  sudo mkdir -p "$dir"
  printf '{\n  "ExtensionInstallForcelist": ["%s;%s"]\n}\n' "$EXTENSION_ID" "$UPDATE_URL" \
    | sudo tee "${dir}/letsmarknow.json" >/dev/null
  say "Policy written. It only takes effect if ${UPDATE_URL} hosts a valid"
  say "update manifest + .crx, and unmanaged consumer Chrome may ignore it."
  say "Restart the browser and check chrome://policy."
}

main() {
  local browser
  browser="$(detect_browser)"
  if [ -z "$browser" ]; then
    say "No Chrome/Chromium/Edge/Brave found in PATH. Install one first, or pass --browser."
  else
    say "Browser detected: ${browser}"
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
      say "  GITHUB_TOKEN=<token> bash install-linux.sh" >&2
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
  if command -v unzip >/dev/null 2>&1; then
    unzip -q -o "$TMP_ZIP" -d "$INSTALL_DIR"
  elif command -v python3 >/dev/null 2>&1; then
    python3 -m zipfile -e "$TMP_ZIP" "$INSTALL_DIR"
  else
    say "ERROR: unzip or python3 is required to extract." >&2; exit 1
  fi
  # Flatten a single wrapping folder if the zip has one.
  if [ ! -f "${INSTALL_DIR}/manifest.json" ]; then
    local inner
    inner="$(find "$INSTALL_DIR" -maxdepth 2 -name manifest.json | head -n 1)"
    if [ -n "$inner" ]; then
      local inner_dir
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
  if copy_clipboard "$INSTALL_DIR"; then
    say "Folder path copied to clipboard."
  fi
  say ""
  say "Chrome blocks silent install of non-Web-Store extensions, so finish with 3 clicks:"
  say "  1. Turn on Developer mode (top right of the extensions page)"
  say "  2. Click Load unpacked"
  say "  3. Paste / select: ${INSTALL_DIR}"
  say "Already installed before? Click the reload icon on the LetsMarkNow card instead."
  say "Web app: https://letsmarknow.riseup-asia.co/web/app"

  if [ "$OPEN_BROWSER" -eq 1 ] && [ -n "$browser" ]; then
    local cmd url
    cmd="$(browser_cmd "$browser")"
    url="$(extensions_url "$browser")"
    if [ -n "$cmd" ]; then
      say "Opening ${url} ..."
      nohup "$cmd" "$url" >/dev/null 2>&1 &
    fi
  fi
}

main "$@"
