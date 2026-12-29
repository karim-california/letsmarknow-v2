#!/usr/bin/env bash
# LetsMarkNow extension installer wrapper for macOS (double-clickable).
# Runs install-macos.sh next to this file; downloads it from GitHub
# first if this .command was downloaded on its own.
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="${DIR}/install-macos.sh"
if [ ! -f "$SCRIPT" ]; then
  echo "Downloading install-macos.sh from GitHub..."
  curl -fsSL "https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-macos.sh" -o "$SCRIPT" || {
    echo "Download failed. If the repo is private, clone it and run installer/install-macos.sh instead."
    read -r -p "Press Enter to close..." _
    exit 1
  }
fi
bash "$SCRIPT" "$@"
echo ""
read -r -p "Press Enter to close..." _
