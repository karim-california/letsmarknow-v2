# Extension update hosting (enterprise policy mode only)

This folder is served at `https://letsmarknow.riseup-asia.co/extension/`.

- `updates.xml` — Chrome update manifest template. Bump `version` on
  every release to match the extension manifest version.
- `letsmarknow-extension.crx` — signed extension package. **Not in git.**
  Create it with `installer/pack-crx.sh` (Linux/macOS) or
  `installer/pack-crx.ps1` (Windows), then upload the `.crx` into this
  folder on the server (cPanel File Manager: `letsmarknow/public/extension/`).

The private signing key lives OUTSIDE the repo
(`~/.letsmarknow/extension.pem` by default). Never commit it, never
upload it. Losing it means a new extension ID for policy installs.

Honest limit: `ExtensionInstallForcelist` policy pointing at a
non-Web-Store update URL generally requires a managed device / Chrome
Browser Cloud Management. On unmanaged consumer Chrome it may be
ignored. The normal-user automation is the LetsMarkNow launcher
shortcut created by the installers; the permanent fix is the Chrome
Web Store.
