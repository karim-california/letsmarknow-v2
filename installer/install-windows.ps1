# LetsMarkNow extension installer for Windows (PowerShell 5.1+).
#
# Downloads the latest extension zip from GitHub Releases, extracts it to
# %LOCALAPPDATA%\LetsMarkNow\extension, creates LetsMarkNow shortcuts
# (Desktop + Start Menu) that start the browser with the extension
# loaded, and launches it once. No extension-page clicks: the shortcut
# runs launch-windows.ps1, which loads the extension through Chrome's
# DevTools Protocol (Extensions.loadUnpacked, needed since Chrome 137+
# ignores --load-extension) in a dedicated LetsMarkNow browser profile, so
# it works even if Chrome is already running. Sign in once in that
# window. Pinning the extension icon cannot be forced.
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
$ProfileDir = Join-Path $env:LOCALAPPDATA "LetsMarkNow\profile"
$WebAppUrl = "https://letsmarknow.riseup-asia.co/web/app"
$LogFile = Join-Path $env:LOCALAPPDATA "LetsMarkNow\launch.log"
$BaseDir = Join-Path $env:LOCALAPPDATA "LetsMarkNow"
$LauncherFile = Join-Path $BaseDir "launch-windows.ps1"
$LauncherUrl = "https://raw.githubusercontent.com/$Repo/main/installer/launch-windows.ps1"
# Chrome 137+ removed the --load-extension command-line switch from
# branded Chrome; this flag restores it. Harmless on older Chrome and
# on Chromium/Edge/Brave builds that never removed it.
$LoadExtensionFlag = "--disable-features=DisableLoadExtensionCommandLineSwitch"
# Start URL is the browser new-tab page: the extension overrides it
# (chrome_url_overrides.newtab = app.html), so the launcher opens the
# extension view itself, not the web app. Edge/Brave use their own
# scheme for the same override.
function Get-StartUrl {
    param([string]$Name)
    switch ($Name) {
        "edge" { return "edge://newtab" }
        "brave" { return "brave://newtab" }
        default { return "chrome://newtab" }
    }
}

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
        Write-Host "Admin permission needed for policy mode. Click Yes on the Windows prompt..."
        $args = "-NoProfile -ExecutionPolicy Bypass -File `"$PSCommandPath`" -Policy -Browser $Name"
        Start-Process -FilePath "powershell.exe" -ArgumentList $args -Verb RunAs -Wait
        return
    }
    Write-Host "Writing enterprise policy to $key ..."
    if (-not (Test-Path $key)) { New-Item -Path $key -Force | Out-Null }
    New-ItemProperty -Path $key -Name "1" -Value "$ExtensionId;$UpdateUrl" -PropertyType String -Force | Out-Null
    Write-Host "Policy written. It only takes effect if $UpdateUrl hosts a valid"
    Write-Host "update manifest + .crx, and unmanaged consumer Chrome may ignore it."
    Write-Host "Restart the browser and check chrome://policy."
}

function Install-Launcher {
    # Copy the CDP launcher wrapper next to the extension/profile.
    # When this installer itself was piped from GitHub (irm | iex) there
    # is no local file, so download the wrapper from the same repo.
    if (-not (Test-Path $BaseDir)) { New-Item -ItemType Directory -Path $BaseDir -Force | Out-Null }
    $local = $null
    if ($PSCommandPath) {
        $candidate = Join-Path (Split-Path $PSCommandPath -Parent) "launch-windows.ps1"
        if (Test-Path $candidate) { $local = $candidate }
    }
    if ($local) {
        Copy-Item $local $LauncherFile -Force
    } else {
        $headers = @{ "User-Agent" = "LetsMarkNow-Installer" }
        $token = $env:GITHUB_TOKEN
        if (-not $token) { $token = $env:GH_TOKEN }
        if ($token) { $headers["Authorization"] = "Bearer $token" }
        Invoke-WebRequest -Uri $LauncherUrl -OutFile $LauncherFile -Headers $headers -UseBasicParsing
    }
    Write-Host "Launcher installed: $LauncherFile"
}

function New-LetsMarkNowShortcuts {
    param([string]$Exe, [string]$Name)
    if (-not (Test-Path $ProfileDir)) { New-Item -ItemType Directory -Path $ProfileDir -Force | Out-Null }
    $startUrl = Get-StartUrl $Name
    $arguments = "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$LauncherFile`" -BrowserExe `"$Exe`" -BrowserName $Name -ExtensionDir `"$InstallDir`" -ProfileDir `"$ProfileDir`" -StartUrl $startUrl -LogFile `"$LogFile`""
    $shell = New-Object -ComObject WScript.Shell
    $targets = @(
        (Join-Path ([Environment]::GetFolderPath("Desktop")) "LetsMarkNow.lnk"),
        (Join-Path ([Environment]::GetFolderPath("Programs")) "LetsMarkNow.lnk")
    )
    foreach ($linkPath in $targets) {
        $shortcut = $shell.CreateShortcut($linkPath)
        $shortcut.TargetPath = "powershell.exe"
        $shortcut.Arguments = $arguments
        $shortcut.WorkingDirectory = $BaseDir
        $shortcut.IconLocation = "$Exe,0"
        $shortcut.Description = "LetsMarkNow extension"
        $shortcut.Save()
        Write-Host "Shortcut created: $linkPath"
    }
    return $arguments
}

function Write-LaunchLog {
    param([string]$Exe, [string]$Name, [string]$Arguments)
    $version = "unknown"
    try {
        $v = (Get-Item $Exe).VersionInfo.ProductVersion
        if ($v) { $version = $v }
    } catch { }
    $lines = @(
        "LetsMarkNow launch log",
        "Date: $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')",
        "Browser: $Name",
        "Browser exe: $Exe",
        "Browser version: $version",
        "Extension folder: $InstallDir",
        "Profile folder: $ProfileDir",
        "Launch command: powershell.exe $Arguments"
    )
    $logDir = Split-Path $LogFile -Parent
    if (-not (Test-Path $logDir)) { New-Item -ItemType Directory -Path $logDir -Force | Out-Null }
    Set-Content -Path $LogFile -Value $lines -Encoding ASCII
    return $version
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
if ($found.Exe) {
    Install-Launcher
    $launchArgs = New-LetsMarkNowShortcuts $found.Exe $found.Name
    $browserVersion = Write-LaunchLog $found.Exe $found.Name $launchArgs
    Write-Host "Browser version: $browserVersion"
    Write-Host ""
    Write-Host "Done. LetsMarkNow opens in its own browser window with the"
    Write-Host "extension already loaded - no extension-page clicks needed."
    Write-Host "Sign in once in that window. Next time, use the LetsMarkNow"
    Write-Host "shortcut on your Desktop or Start Menu."
    Write-Host "Web app: $WebAppUrl"
    Write-Host "If the extension does not appear, send us this log file:"
    Write-Host "  $LogFile"
    if (-not $NoOpen) {
        Write-Host "Launching LetsMarkNow..."
        Start-Process -FilePath "powershell.exe" -ArgumentList $launchArgs -WindowStyle Hidden
    }
} else {
    Write-Host "No browser found; install Chrome/Chromium/Edge/Brave, then re-run."
    Write-Host "Manual fallback: load $InstallDir as unpacked in the extensions page."
}
