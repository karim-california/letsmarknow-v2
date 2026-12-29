# Pack the built extension into a signed .crx for enterprise policy hosting.
#
# Usage:
#   npm run build:extension
#   .\installer\pack-crx.ps1 [-ExtensionDir dist\extension] [-Out letsmarknow-extension.crx]
#
# The private key is stored OUTSIDE the repo at
# %USERPROFILE%\.letsmarknow\extension.pem (override with LMN_CRX_KEY).
# It is created by Chrome on first pack. NEVER commit or upload the .pem.
# Upload the resulting .crx to the server folder
# letsmarknow/public/extension/letsmarknow-extension.crx and bump the
# version in server/public/extension/updates.xml to match.
[CmdletBinding()]
param(
    [string]$ExtensionDir = "dist\extension",
    [string]$Out = "letsmarknow-extension.crx"
)

$ErrorActionPreference = "Stop"
$Key = $env:LMN_CRX_KEY
if (-not $Key) { $Key = Join-Path $env:USERPROFILE ".letsmarknow\extension.pem" }

if (-not (Test-Path (Join-Path $ExtensionDir "manifest.json"))) {
    throw "$ExtensionDir\manifest.json not found. Run: npm run build:extension"
}

$chrome = $null
foreach ($candidate in @(
    "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
    "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
    "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
)) {
    if (Test-Path $candidate) { $chrome = $candidate; break }
}
if (-not $chrome) { throw "Chrome not found; it is needed to pack the .crx." }

$keyDir = Split-Path $Key -Parent
if (-not (Test-Path $keyDir)) { New-Item -ItemType Directory -Path $keyDir -Force | Out-Null }
$extAbs = (Resolve-Path $ExtensionDir).Path

if (Test-Path $Key) {
    & $chrome "--pack-extension=$extAbs" "--pack-extension-key=$Key"
} else {
    Write-Host "No key yet: Chrome will create one next to the extension folder."
    & $chrome "--pack-extension=$extAbs"
    $generatedPem = Join-Path (Split-Path $extAbs -Parent) ((Split-Path $extAbs -Leaf) + ".pem")
    if (Test-Path $generatedPem) {
        Move-Item $generatedPem $Key -Force
        Write-Host "Private key saved OUTSIDE repo: $Key (never commit/upload it)"
    }
}

$generatedCrx = Join-Path (Split-Path $extAbs -Parent) ((Split-Path $extAbs -Leaf) + ".crx")
if (-not (Test-Path $generatedCrx)) { throw ".crx was not created." }
Move-Item $generatedCrx $Out -Force
Write-Host "Created: $Out"
Write-Host "Upload it to letsmarknow/public/extension/letsmarknow-extension.crx"
Write-Host "and bump version in server/public/extension/updates.xml."
