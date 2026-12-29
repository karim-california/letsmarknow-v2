#!/usr/bin/env bash
# LetsMarkNow extension installer for macOS.
#
# Downloads the latest extension zip from GitHub Releases, extracts it to
# ~/Library/Application Support/LetsMarkNow/extension, creates a
# LetsMarkNow.app launcher in ~/Applications that starts the browser with
# the extension loaded, and launches it once. No extension-page clicks:
# the launcher runs launch.py, which loads the extension through
# Chrome's DevTools Protocol (Extensions.loadUnpacked, needed since
# Chrome 137+ ignores --load-extension) in a dedicated LetsMarkNow
# browser profile, so it works even
# if Chrome is already running. Sign in once
# in that window. Pinning the icon cannot be forced.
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
PROFILE_DIR="${HOME}/Library/Application Support/LetsMarkNow/profile"
WEB_APP_URL="https://letsmarknow.riseup-asia.co/web/app"
LOG_FILE="${HOME}/Library/Application Support/LetsMarkNow/launch.log"
BASE_DIR="${HOME}/Library/Application Support/LetsMarkNow"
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

write_launch_log() {
  local browser="$1" app version plist
  app="$(app_name "$browser")"
  version="unknown"
  for plist in "/Applications/${app}.app/Contents/Info.plist" \
               "${HOME}/Applications/${app}.app/Contents/Info.plist"; do
    if [ -f "$plist" ]; then
      version="$(defaults read "${plist%.plist}" CFBundleShortVersionString 2>/dev/null || echo unknown)"
      break
    fi
  done
  mkdir -p "$(dirname "$LOG_FILE")"
  {
    printf 'LetsMarkNow launch log\n'
    printf 'Date: %s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
    printf 'Browser: %s\n' "$app"
    printf 'Browser version: %s\n' "$version"
    printf 'Extension folder: %s\n' "$INSTALL_DIR"
    printf 'Profile folder: %s\n' "$PROFILE_DIR"
    printf 'Launch command: python3 "%s" --browser-cmd "/Applications/%s.app/Contents/MacOS/%s" --extension-dir "%s" --profile-dir "%s" --start-url %s --log-file "%s"\n' \
      "$LAUNCHER_FILE" "$app" "$app" "$INSTALL_DIR" "$PROFILE_DIR" "$START_URL" "$LOG_FILE"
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
    if [ -n "$token" ]; then
      curl -fL -H "Authorization: Bearer ${token}" -o "$LAUNCHER_FILE" "$LAUNCHER_URL"
    else
      curl -fL -o "$LAUNCHER_FILE" "$LAUNCHER_URL"
    fi
  fi
  chmod +x "$LAUNCHER_FILE"
  say "Launcher installed: ${LAUNCHER_FILE}"
}

browser_exe() {
  local app="$1"
  if [ -x "/Applications/${app}.app/Contents/MacOS/${app}" ]; then
    echo "/Applications/${app}.app/Contents/MacOS/${app}"
  else
    echo "${HOME}/Applications/${app}.app/Contents/MacOS/${app}"
  fi
}

create_launcher() {
  local app="$1" browser="$2" exe
  exe="$(browser_exe "$app")"
  local app_dir="${HOME}/Applications/LetsMarkNow.app"
  mkdir -p "${app_dir}/Contents/MacOS" "$PROFILE_DIR"
  cat > "${app_dir}/Contents/Info.plist" <<'EOF'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>CFBundleName</key><string>LetsMarkNow</string>
  <key>CFBundleDisplayName</key><string>LetsMarkNow</string>
  <key>CFBundleIdentifier</key><string>co.riseup-asia.letsmarknow.launcher</string>
  <key>CFBundleVersion</key><string>1.0</string>
  <key>CFBundlePackageType</key><string>APPL</string>
  <key>CFBundleExecutable</key><string>LetsMarkNow</string>
</dict>
</plist>
EOF
  cat > "${app_dir}/Contents/MacOS/LetsMarkNow" <<EOF
#!/bin/bash
exec /usr/bin/python3 "${LAUNCHER_FILE}" --browser-cmd "${exe}" --browser-name ${browser} --extension-dir "${INSTALL_DIR}" --profile-dir "${PROFILE_DIR}" --start-url ${START_URL} --log-file "${LOG_FILE}"
EOF
  chmod +x "${app_dir}/Contents/MacOS/LetsMarkNow"
  say "Launcher created: ~/Applications/LetsMarkNow.app"
}

main() {
  local browser
  browser="$(detect_browser)"
  START_URL="$(start_url "$browser")"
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
  if [ -n "$browser" ]; then
    install_launcher
    create_launcher "$(app_name "$browser")" "$browser"
    write_launch_log "$browser"
    say ""
    say "Done. LetsMarkNow opens in its own browser window with the"
    say "extension already loaded - no extension-page clicks needed."
    say "Sign in once in that window. Next time, open LetsMarkNow.app"
    say "from ~/Applications (drag it to the Dock if you like)."
    say "Web app: ${WEB_APP_URL}"
    say "If the extension does not appear, send us this log file:"
    say "  ${LOG_FILE}"
    if [ "$OPEN_BROWSER" -eq 1 ]; then
      say "Launching LetsMarkNow..."
      open "${HOME}/Applications/LetsMarkNow.app" || true
    fi
  else
    say "No browser found; install Chrome/Chromium/Edge/Brave, then re-run."
    say "Manual fallback: load ${INSTALL_DIR} as unpacked in the extensions page."
  fi
}

main "$@"
