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

1. Downloads `letsmarknow-extension.zip` from the latest GitHub Release
   (`releases/latest/download/letsmarknow-extension.zip`).
2. Extracts it to a stable per-user folder:
   - Windows: `%LOCALAPPDATA%\LetsMarkNow\extension`
   - Ubuntu/Linux: `~/.local/share/letsmarknow/extension`
   - macOS: `~/Library/Application Support/LetsMarkNow/extension`
3. Detects Chrome / Chromium / Edge / Brave, copies the folder path to
   the clipboard, and opens the browser's extensions page.

## The honest Chrome limitation

**Chrome does not allow silent installation of extensions that are not
on the Chrome Web Store for normal users.** No script can bypass that
without admin/enterprise policy, and pretending otherwise would be
dishonest. So the installer automates everything up to the last step,
and you finish with 3 clicks:

1. Turn on **Developer mode** (top right of the extensions page).
2. Click **Load unpacked**.
3. Paste / select the folder path the installer copied
   (macOS file picker: `Cmd+Shift+G`, paste, Enter).

The only ways to get true one-click/silent install are publishing on
the Chrome Web Store, or enterprise policy (below).

## Update

Re-run the same one-liner. It replaces the extension folder with the
latest release, then click the **reload** icon on the LetsMarkNow card
in the extensions page (or restart the browser).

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

- It needs admin rights and a **hosted update manifest plus a signed
  `.crx`** at that URL. Neither is hosted yet, so policy mode will not
  install anything until they are.
- On unmanaged consumer Chrome the policy may be ignored entirely.
- It is meant for managed fleets, not normal users.

## Build from source (fallback)

If there is no GitHub Release yet, or the download fails:

```bash
git clone https://github.com/karim-california/letsmarknow-v2.git
cd letsmarknow-v2
npm ci
npm run build:extension
```

Then load the `dist/extension` folder as unpacked (Developer mode →
Load unpacked), or pass a zip of it to the installer with `--zip` /
`-ZipPath`.

## Releasing

Push a tag `vX.Y.Z` (or run the workflow manually from the Actions
tab). `.github/workflows/release-extension.yml` builds the extension
with production URLs, verifies the manifest has no localhost entries,
zips `dist/extension` as `letsmarknow-extension.zip`, and attaches it
plus these installers to the GitHub Release.
