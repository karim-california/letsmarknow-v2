# LetsMarkNow Extension Installer (Windows, Ubuntu/Linux, macOS)

Installs the LetsMarkNow Chrome extension from GitHub Releases on all
three platforms. The extension talks to the live web app and API at
<https://letsmarknow.riseup-asia.co> — no localhost anywhere.

## One-line install

**Windows** (PowerShell):

```powershell
irm https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-windows.ps1 | iex
```

Or download `install-windows.bat` from the GitHub Release and
double-click it.

**Ubuntu / Linux** (terminal):

```bash
curl -fsSL https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-linux.sh | bash
```

**macOS** (terminal):

```bash
curl -fsSL https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-macos.sh | bash
```

Or download `install-macos.command` from the GitHub Release and
double-click it (right-click → Open the first time if Gatekeeper asks).

> **Private repo note:** while `karim-california/letsmarknow-v2` is
> private, the one-liners and the release-asset download need a GitHub
> token with repo access:
>
> ```powershell
> $env:GITHUB_TOKEN = "<token>"
> irm https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-windows.ps1 -Headers @{Authorization="Bearer $env:GITHUB_TOKEN"} | iex
> ```
>
> ```bash
> GITHUB_TOKEN=<token> bash -c 'curl -fsSL -H "Authorization: Bearer $GITHUB_TOKEN" https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-linux.sh | bash'
> ```
>
> Making the repo (or a separate public releases repo) public removes
> this step for end users. The installers already send `GITHUB_TOKEN` /
> `GH_TOKEN` when set.

## What the installer does

1. Downloads `letsmarknow-extension.zip` from the latest GitHub Release.
2. Extracts it to a stable per-user folder:
   - Windows: `%LOCALAPPDATA%\LetsMarkNow\extension`
   - Ubuntu/Linux: `~/.local/share/letsmarknow/extension`
   - macOS: `~/Library/Application Support/LetsMarkNow/extension`
3. Creates a **LetsMarkNow launcher** (Desktop + Start Menu on Windows,
   app menu + Desktop on Ubuntu, `~/Applications/LetsMarkNow.app` on
   macOS) and launches it once.

That is all. **No extension-page clicks.** The launcher
(`launch-windows.ps1` on Windows, `launch.py` on Ubuntu/macOS, copied
next to the extension by the installer) starts the browser in a
dedicated LetsMarkNow profile and loads the extension through
Chrome's DevTools Protocol (`Extensions.loadUnpacked` with
`--enable-unsafe-extension-debugging`). This is needed because
Chrome 137+ ignores `--load-extension` in branded Chrome and the
restore flag is gone/ineffective by Chrome 146. It then opens the
browser new-tab page, which the extension overrides — so you land in
the extension view itself, not the web app. It works even if Chrome
is already running. Sign in once in that window; next time just use
the LetsMarkNow shortcut/app. The web app stays available separately
at <https://letsmarknow.riseup-asia.co/web/app>.

The launcher stays resident (hidden) while that browser window is
open, because Chrome exits if the DevTools pipe closes. If the
extension does not appear, `launch.log` next to the profile folder
records the browser version, the exact launch command, and the
load result — send that file to support.

Honest limits, plainly:

- It opens in its own LetsMarkNow profile window, separate from your
  main Chrome profile. That is what makes zero-click loading reliable.
- Pinning the extension icon cannot be forced; pin it once if you want.
- A permanent install inside the main Chrome profile still requires
  the Chrome Web Store (or managed enterprise policy below).

## Update

Re-run the same one-liner. It replaces the extension folder and
relaunches LetsMarkNow with the new version.

## Options

All installers accept:

- Browser choice: `-Browser edge` (Windows) / `--browser edge`
  (Linux/macOS). Values: `chrome`, `chromium`, `edge`, `brave`.
- Local zip instead of downloading: `-ZipPath file.zip` /
  `--zip file.zip`.
- Do not open the browser: `-NoOpen` / `--no-open`.

## Enterprise policy mode (admins only)

`-Policy` (Windows, admin PowerShell) / `--policy` (Linux/macOS, sudo)
writes an `ExtensionInstallForcelist` policy for extension ID
`pnfhjpjocddcolcnlginjoblglphhgpm`, pointing at the update manifest
`https://letsmarknow.riseup-asia.co/extension/updates.xml`
(template: `installer/updates.xml`).

Read this before using it:

- The user only clicks OK: Windows shows the UAC prompt, Linux/macOS
  ask for the sudo password. Everything else is automatic.
- It needs a **hosted update manifest plus a signed `.crx`** at that
  URL. The manifest template is in `server/public/extension/updates.xml`;
  create the `.crx` with `installer/pack-crx.sh` / `pack-crx.ps1`
  (private key stays outside the repo) and upload it next to the
  manifest. Until the `.crx` is hosted, policy mode installs nothing.
- Force-install from a non-store URL generally requires a managed
  device / Chrome Browser Cloud Management. On unmanaged consumer
  Chrome the policy may be ignored entirely.
- For normal users, the launcher above is the working automation.
  The permanent fix is publishing on the Chrome Web Store.

## Build from source (fallback)

If there is no GitHub Release yet, or the download fails:

```bash
git clone https://github.com/karim-california/letsmarknow-v2.git
cd letsmarknow-v2
npm ci
npm run build:extension
```

Then zip it and pass it to the installer with `--zip` / `-ZipPath`,
which creates the launcher as usual.

## Releasing

Push a tag `vX.Y.Z` (or run the workflow manually from the Actions
tab). `.github/workflows/release-extension.yml` builds the extension
with production URLs, verifies the manifest has no localhost entries,
zips `dist/extension` as `letsmarknow-extension.zip`, and attaches it
plus these installers to the GitHub Release.
