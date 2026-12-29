#!/usr/bin/env bash
# LetsMarkNow extension installer for Ubuntu / Linux.
#
# Downloads the latest extension zip from GitHub Releases, extracts it to
# ~/.local/share/letsmarknow/extension, creates a "LetsMarkNow" launcher
# (app menu + Desktop) that starts the browser with the extension loaded,
# and launches it once. No extension-page clicks: the launcher runs
# launch.py, which loads the extension through Chrome's DevTools
# Protocol (Extensions.loadUnpacked, needed since Chrome 137+ ignores
# --load-extension) in a dedicated LetsMarkNow browser profile, so it
# works even if Chrome is already running. Sign in once in that window.
# Pinning the extension icon cannot be forced; pin it once if you want.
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
PROFILE_DIR="${HOME}/.local/share/letsmarknow/profile"
WEB_APP_URL="https://letsmarknow.riseup-asia.co/web/app"
LOG_FILE="${HOME}/.local/share/letsmarknow/launch.log"
BASE_DIR="${HOME}/.local/share/letsmarknow"
LAUNCHER_FILE="${BASE_DIR}/launch.py"
LAUNCHER_URL="https://raw.githubusercontent.com/${REPO}/main/installer/launch.py"
# Chrome 137+ removed the --load-extension command-line switch from
# branded Chrome; this flag restores it. Harmless on older Chrome and
# on Chromium/Edge/Brave builds that never removed it.
LOAD_EXTENSION_FLAG="--disable-features=DisableLoadExtensionCommandLineSwitch"
# Start URL is the browser new-tab page: the extension overrides it
# (chrome_url_overrides.newtab = app.html), so the launcher opens the
# extension view itself, not the web app. Edge/Brave use their own
# scheme for the same override.
START_URL="chrome://newtab"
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

start_url() {
  case "$1" in
    edge) echo "edge://newtab" ;;
    brave) echo "brave://newtab" ;;
    *) echo "chrome://newtab" ;;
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

write_launch_log() {
  local cmd="$1" browser="$2" version
  version="$("$cmd" --version 2>/dev/null | head -n 1 || true)"
  [ -n "$version" ] || version="unknown"
  mkdir -p "$(dirname "$LOG_FILE")"
  {
    printf 'LetsMarkNow launch log\n'
    printf 'Date: %s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
    printf 'Browser: %s\n' "$browser"
    printf 'Browser command: %s\n' "$cmd"
    printf 'Browser version: %s\n' "$version"
    printf 'Extension folder: %s\n' "$INSTALL_DIR"
    printf 'Profile folder: %s\n' "$PROFILE_DIR"
    printf 'Launch command: python3 %s --browser-cmd %s --extension-dir %s --profile-dir %s --start-url %s --log-file %s\n' \
      "$LAUNCHER_FILE" "$cmd" "$INSTALL_DIR" "$PROFILE_DIR" "$START_URL" "$LOG_FILE"
  } > "$LOG_FILE"
  say "Browser version: ${version}"
}

install_launcher() {
  # Copy the CDP launcher wrapper next to the extension/profile. When
  # this installer itself was piped from GitHub (curl | bash) there is
  # no local file, so download the wrapper from the same repo.
  mkdir -p "$BASE_DIR"
  local script_dir=""
  if [ -n "${BASH_SOURCE[0]:-}" ] && [ -f "${BASH_SOURCE[0]}" ]; then
    script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  fi
  if [ -n "$script_dir" ] && [ -f "${script_dir}/launch.py" ]; then
    cp "${script_dir}/launch.py" "$LAUNCHER_FILE"
  else
    local token="${GITHUB_TOKEN:-${GH_TOKEN:-}}"
    if command -v curl >/dev/null 2>&1; then
      if [ -n "$token" ]; then
        curl -fL -H "Authorization: Bearer ${token}" -o "$LAUNCHER_FILE" "$LAUNCHER_URL"
      else
        curl -fL -o "$LAUNCHER_FILE" "$LAUNCHER_URL"
      fi
    else
      wget -O "$LAUNCHER_FILE" "$LAUNCHER_URL"
    fi
  fi
  chmod +x "$LAUNCHER_FILE"
  say "Launcher installed: ${LAUNCHER_FILE}"
}

create_launcher() {
  local cmd="$1" browser="$2"
  local apps_dir="${HOME}/.local/share/applications"
  mkdir -p "$apps_dir" "$PROFILE_DIR"
  local desktop_file="${apps_dir}/letsmarknow.desktop"
  cat > "$desktop_file" <<EOF
[Desktop Entry]
Type=Application
Name=LetsMarkNow
Comment=LetsMarkNow extension
Exec=python3 "${LAUNCHER_FILE}" --browser-cmd "${cmd}" --browser-name ${browser} --extension-dir "${INSTALL_DIR}" --profile-dir "${PROFILE_DIR}" --start-url ${START_URL} --log-file "${LOG_FILE}"
Terminal=false
Categories=Network;WebBrowser;
StartupNotify=true
EOF
  chmod +x "$desktop_file"
  if [ -d "${HOME}/Desktop" ]; then
    cp "$desktop_file" "${HOME}/Desktop/LetsMarkNow.desktop"
    chmod +x "${HOME}/Desktop/LetsMarkNow.desktop"
  fi
  say "Launcher created: LetsMarkNow (app menu + Desktop if present)"
}

launch_now() {
  local cmd="$1" browser="$2"
  mkdir -p "$PROFILE_DIR"
  say "Launching LetsMarkNow with the extension loaded..."
  nohup python3 "$LAUNCHER_FILE" --browser-cmd "$cmd" --browser-name "$browser" \
    --extension-dir "$INSTALL_DIR" --profile-dir "$PROFILE_DIR" \
    --start-url "$START_URL" --log-file "$LOG_FILE" >/dev/null 2>&1 &
}

main() {
  local browser
  browser="$(detect_browser)"
  START_URL="$(start_url "$browser")"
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
  if [ -n "$browser" ]; then
    local cmd
    cmd="$(browser_cmd "$browser")"
    if [ -n "$cmd" ]; then
      install_launcher
      create_launcher "$cmd" "$browser"
      write_launch_log "$cmd" "$browser"
      say ""
      say "Done. LetsMarkNow opens in its own browser window with the"
      say "extension already loaded - no extension-page clicks needed."
      say "Sign in once in that window. Next time, use the LetsMarkNow"
      say "launcher in your app menu / Desktop."
      say "Web app: ${WEB_APP_URL}"
      say "If the extension does not appear, send us this log file:"
      say "  ${LOG_FILE}"
      if [ "$OPEN_BROWSER" -eq 1 ]; then
        launch_now "$cmd" "$browser"
      fi
    else
      say "Browser command not found; manual fallback: load ${INSTALL_DIR} as unpacked."
    fi
  else
    say "No browser found; install Chrome/Chromium/Edge/Brave, then re-run."
    say "Manual fallback: load ${INSTALL_DIR} as unpacked in the extensions page."
  fi
}

main "$@"
