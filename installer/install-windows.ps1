# LetsMarkNow extension installer for Windows (PowerShell 5.1+).
#
# Downloads the latest extension zip from GitHub Releases, extracts it to
# %LOCALAPPDATA%\LetsMarkNow\extension, copies that folder path to the
# clipboard, and opens the browser extensions page.
#
# Chrome does not allow silent installation of extensions that are not on
# the Chrome Web Store for normal users, so the last step is 3 clicks:
#   1. Turn on "Developer mode" (top right)
#   2. Click "Load unpacked"
#   3. Paste / select the folder path this script copied
#
# Usage:
#   irm https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-windows.ps1 | iex
#   .\install-windows.ps1 [-Browser chrome|chromium|edge|brave] [-ZipPath FILE] [-NoOpen] [-Policy]
#
# -Policy writes an enterprise ExtensionInstallForcelist registry policy
# instead. It needs an admin PowerShell, a hosted update manifest
# (updates.xml + .crx), and may be ignored on unmanaged consumer Chrome.
# See installer/README.md.
[CmdletBinding()]
param(
    [ValidateSet("", "chrome", "chromium", "edge", "brave")]
    [string]$Browser = "",
    [string]$ZipPath = "",
    [switch]$NoOpen,
    [switch]$Policy
)

$ErrorActionPreference = "Stop"
$Repo = "karim-california/letsmarknow-v2"
$Asset = "letsmarknow-extension.zip"
$DownloadUrl = "https://github.com/$Repo/releases/latest/download/$Asset"
$ExtensionId = "pnfhjpjocddcolcnlginjoblglphhgpm"
$UpdateUrl = "https://letsmarknow.riseup-asia.co/extension/updates.xml"
$InstallDir = Join-Path $env:LOCALAPPDATA "LetsMarkNow\extension"

function Get-BrowserExe {
    param([string]$Name)
    $candidates = @()
    switch ($Name) {
        "chrome" {
            $candidates = @(
                "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
                "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
                "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
            )
        }
        "chromium" {
            $candidates = @(
                "$env:LOCALAPPDATA\Chromium\Application\chrome.exe",
                "$env:ProgramFiles\Chromium\Application\chrome.exe"
            )
        }
        "edge" {
            $candidates = @(
                "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe",
                "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe"
            )
        }
        "brave" {
            $candidates = @(
                "$env:ProgramFiles\BraveSoftware\Brave-Browser\Application\brave.exe",
                "${env:ProgramFiles(x86)}\BraveSoftware\Brave-Browser\Application\brave.exe",
                "$env:LOCALAPPDATA\BraveSoftware\Brave-Browser\Application\brave.exe"
            )
        }
    }
    foreach ($path in $candidates) {
        if ($path -and (Test-Path $path)) { return $path }
    }
    return $null
}

function Find-Browser {
    if ($Browser) {
        $exe = Get-BrowserExe $Browser
        return @{ Name = $Browser; Exe = $exe }
    }
    foreach ($name in @("chrome", "chromium", "edge", "brave")) {
        $exe = Get-BrowserExe $name
        if ($exe) { return @{ Name = $name; Exe = $exe } }
    }
    return @{ Name = ""; Exe = $null }
}

function Get-ExtensionsUrl {
    param([string]$Name)
    switch ($Name) {
        "edge" { return "edge://extensions" }
        "brave" { return "brave://extensions" }
        default { return "chrome://extensions" }
    }
}

function Write-Policy {
    param([string]$Name)
    $key = switch ($Name) {
        "chrome" { "HKLM:\SOFTWARE\Policies\Google\Chrome\ExtensionInstallForcelist" }
        "chromium" { "HKLM:\SOFTWARE\Policies\Chromium\ExtensionInstallForcelist" }
        "edge" { "HKLM:\SOFTWARE\Policies\Microsoft\Edge\ExtensionInstallForcelist" }
        "brave" { "HKLM:\SOFTWARE\Policies\BraveSoftware\Brave\ExtensionInstallForcelist" }
        default { $null }
    }
    if (-not $key) {
        throw "-Policy needs a detected browser (chrome, chromium, edge, brave)."
    }
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw "-Policy needs an admin PowerShell (right-click, Run as administrator)."
    }
    Write-Host "Writing enterprise policy to $key ..."
    if (-not (Test-Path $key)) { New-Item -Path $key -Force | Out-Null }
    New-ItemProperty -Path $key -Name "1" -Value "$ExtensionId;$UpdateUrl" -PropertyType String -Force | Out-Null
    Write-Host "Policy written. It only takes effect if $UpdateUrl hosts a valid"
    Write-Host "update manifest + .crx, and unmanaged consumer Chrome may ignore it."
    Write-Host "Restart the browser and check chrome://policy."
}

$found = Find-Browser
if ($found.Name) {
    Write-Host "Browser detected: $($found.Name) ($($found.Exe))"
} else {
    Write-Host "No Chrome/Chromium/Edge/Brave found. Install one first, or pass -Browser."
}

if ($Policy) {
    Write-Policy $found.Name
    exit 0
}

$tmpZip = Join-Path $env:TEMP ("letsmarknow-extension-" + [Guid]::NewGuid().ToString("N") + ".zip")
try {
    if ($ZipPath) {
        Write-Host "Using local zip: $ZipPath"
        Copy-Item $ZipPath $tmpZip -Force
    } else {
        Write-Host "Downloading $DownloadUrl"
        $headers = @{ "User-Agent" = "LetsMarkNow-Installer" }
        $token = $env:GITHUB_TOKEN
        if (-not $token) { $token = $env:GH_TOKEN }
        if ($token) { $headers["Authorization"] = "Bearer $token" }
        try {
            Invoke-WebRequest -Uri $DownloadUrl -OutFile $tmpZip -Headers $headers -UseBasicParsing
        } catch {
            Write-Host ""
            Write-Host "Download failed: $($_.Exception.Message)"
            Write-Host "If the GitHub repo is private, set GITHUB_TOKEN first:"
            Write-Host '  $env:GITHUB_TOKEN = "<token>"; .\install-windows.ps1'
            Write-Host "Or build from source:"
            Write-Host "  git clone https://github.com/$Repo.git; cd letsmarknow-v2"
            Write-Host "  npm ci; npm run build:extension"
            Write-Host "  then load the dist\extension folder as unpacked."
            exit 1
        }
    }

    $parent = Split-Path $InstallDir -Parent
    if (-not (Test-Path $parent)) { New-Item -ItemType Directory -Path $parent -Force | Out-Null }
    $oldDir = "$InstallDir.old"
    if (Test-Path $oldDir) { Remove-Item $oldDir -Recurse -Force }
    if (Test-Path $InstallDir) { Move-Item $InstallDir $oldDir }
    New-Item -ItemType Directory -Path $InstallDir -Force | Out-Null

    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::ExtractToDirectory($tmpZip, $InstallDir)

    if (-not (Test-Path (Join-Path $InstallDir "manifest.json"))) {
        $inner = Get-ChildItem -Path $InstallDir -Filter "manifest.json" -Recurse -Depth 1 |
            Select-Object -First 1
        if ($inner) {
            Copy-Item -Path (Join-Path $inner.DirectoryName "*") -Destination $InstallDir -Recurse -Force
        }
    }
    if (-not (Test-Path (Join-Path $InstallDir "manifest.json"))) {
        throw "manifest.json not found after extract in $InstallDir"
    }
    if (Test-Path $oldDir) { Remove-Item $oldDir -Recurse -Force }
} finally {
    if (Test-Path $tmpZip) { Remove-Item $tmpZip -Force -ErrorAction SilentlyContinue }
}

Write-Host ""
Write-Host "LetsMarkNow extension extracted to:"
Write-Host "  $InstallDir"
try {
    Set-Clipboard -Value $InstallDir
    Write-Host "Folder path copied to clipboard."
} catch {
    Write-Host "(Could not copy to clipboard; copy the path above manually.)"
}
Write-Host ""
Write-Host "Chrome blocks silent install of non-Web-Store extensions, so finish with 3 clicks:"
Write-Host "  1. Turn on Developer mode (top right of the extensions page)"
Write-Host "  2. Click Load unpacked"
Write-Host "  3. Paste / select: $InstallDir"
Write-Host "Already installed before? Click the reload icon on the LetsMarkNow card instead."
Write-Host "Web app: https://letsmarknow.riseup-asia.co/web/app"

if (-not $NoOpen -and $found.Exe) {
    $url = Get-ExtensionsUrl $found.Name
    Write-Host "Opening $url ..."
    Start-Process -FilePath $found.Exe -ArgumentList $url
}
