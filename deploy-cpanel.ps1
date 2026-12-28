# Build a cPanel deploy zip for the LetsMarkNow Laravel + Inertia server.
#
# Usage (Windows PowerShell 5.1):
#   .\deploy-cpanel.ps1                      # composer install --no-dev + npm build + zip
#   .\deploy-cpanel.ps1 -SkipBuild           # zip only (vendor\ and public\build must exist)
#   .\deploy-cpanel.ps1 -AllowExampleEnv     # if server\.env is missing, ship .env.example as .env
#
# Output: letsmarknow-cpanel-<DD-MMM-YY>.zip in the repo root, containing server/
# (with vendor/, public/build/ and .env). Extract it in the folder that holds
# server/ on cPanel; the subdomain document root is server/public.
#
# Excluded: node_modules, database\*.sqlite*, storage logs/cache/sessions
# (plus compiled views, testing and inertia-devtools artifacts), tests, .git,
# bootstrap\cache\*.php, .phpunit.result.cache, .env.* backups (except
# .env.example), and the public\storage link (recreate with
# "php artisan storage:link" on the server if ever needed).
#
# Uses .NET System.IO.Compression.ZipArchive (not Compress-Archive, which is
# slow and unreliable on the thousands of files in vendor\).
[CmdletBinding()]
param(
    [switch]$SkipBuild,
    [switch]$AllowExampleEnv
)

$ErrorActionPreference = 'Stop'

function Fail([string]$Message) {
    Write-Host "ERROR: $Message" -ForegroundColor Red
    exit 1
}

$RepoRoot = $PSScriptRoot
if ([string]::IsNullOrEmpty($RepoRoot)) { $RepoRoot = (Get-Location).Path }
$ServerDir = Join-Path $RepoRoot 'server'
$DateTag = (Get-Date).ToString('dd-MMM-yy', [System.Globalization.CultureInfo]::InvariantCulture)
$ZipName = "letsmarknow-cpanel-$DateTag.zip"
$ZipPath = Join-Path $RepoRoot $ZipName

if (-not (Test-Path -LiteralPath $ServerDir -PathType Container)) {
    Fail "server folder not found at $ServerDir"
}
if (-not (Test-Path -LiteralPath (Join-Path $ServerDir 'composer.json'))) {
    Fail "server\composer.json not found - is this the letsmarknow-v2 repo root?"
}
if (-not (Test-Path -LiteralPath (Join-Path $ServerDir 'package.json'))) {
    Fail "server\package.json not found - is this the letsmarknow-v2 repo root?"
}

# --- Decide which .env goes into the zip -----------------------------------
$EnvPath = Join-Path $ServerDir '.env'
$EnvExamplePath = Join-Path $ServerDir '.env.example'
$EnvSource = $null
$EnvIsExample = $false
if (Test-Path -LiteralPath $EnvPath) {
    $EnvSource = $EnvPath
} elseif ($AllowExampleEnv) {
    if (-not (Test-Path -LiteralPath $EnvExamplePath)) {
        Fail "server\.env is missing and server\.env.example does not exist either."
    }
    $EnvSource = $EnvExamplePath
    $EnvIsExample = $true
    Write-Host "WARNING: server\.env is missing; shipping server\.env.example as server\.env (-AllowExampleEnv)." -ForegroundColor Yellow
    Write-Host "         That file is NOT production-ready: set APP_KEY, APP_URL and the MySQL"
    Write-Host "         DB_* values in .env on cPanel before running migrations."
} else {
    Fail "server\.env is missing. Create a production-ready server\.env first (see server\README.md), or re-run with -AllowExampleEnv to ship .env.example as a placeholder."
}

# Sanity-warn (never fail) if a real .env does not look production-ready.
# Only non-secret keys are inspected, and their values are never printed.
if (-not $EnvIsExample) {
    $envValues = @{}
    foreach ($line in (Get-Content -LiteralPath $EnvPath)) {
        if ($line -match '^\s*([A-Za-z_][A-Za-z0-9_]*)=(.*)$') {
            $envValues[$Matches[1]] = $Matches[2].Trim()
        }
    }
    if ($envValues['APP_ENV'] -ne 'production') {
        Write-Host "WARNING: server\.env APP_ENV is not 'production'." -ForegroundColor Yellow
    }
    if ($envValues['APP_DEBUG'] -ne 'false') {
        Write-Host "WARNING: server\.env APP_DEBUG is not 'false'." -ForegroundColor Yellow
    }
    if ($envValues['DB_CONNECTION'] -ne 'mysql') {
        Write-Host "WARNING: server\.env DB_CONNECTION is not 'mysql' (cPanel uses MySQL)." -ForegroundColor Yellow
    }
}

# --- Build ------------------------------------------------------------------
function Invoke-Checked([string]$FileName, [string[]]$Arguments) {
    Write-Host "==> $FileName $($Arguments -join ' ') (in server\)"
    & $FileName @Arguments
    if ($LASTEXITCODE -ne 0) {
        Fail "$FileName $($Arguments -join ' ') failed with exit code $LASTEXITCODE"
    }
}

if (-not $SkipBuild) {
    Push-Location $ServerDir
    try {
        Invoke-Checked 'composer' @('install', '--no-dev', '--optimize-autoloader', '--no-interaction')
        if (Test-Path -LiteralPath (Join-Path $ServerDir 'package-lock.json')) {
            Invoke-Checked 'npm' @('ci')
        } else {
            Invoke-Checked 'npm' @('install')
        }
        Invoke-Checked 'npm' @('run', 'build')
    } finally {
        Pop-Location
    }
} else {
    Write-Host "==> -SkipBuild: not running composer install or npm build"
}

if (-not (Test-Path -LiteralPath (Join-Path $ServerDir 'vendor\autoload.php'))) {
    Fail "server\vendor\autoload.php is missing. Run without -SkipBuild so composer install --no-dev runs first."
}
if (-not (Test-Path -LiteralPath (Join-Path $ServerDir 'public\build\manifest.json'))) {
    Fail "server\public\build\manifest.json is missing. Run without -SkipBuild so the frontend assets are built first."
}

# --- Collect files to zip ---------------------------------------------------
# Relative paths use forward slashes, matching the bash script's zip entries.
$ExcludedDirNames = @('node_modules', '.git', 'tests')
$ArtifactDirPrefixes = @(
    'storage/logs/',
    'storage/framework/cache/',
    'storage/framework/sessions/',
    'storage/framework/testing/',
    'storage/inertia-devtools/'
)

function Test-Excluded([string]$RelPath) {
    $name = $RelPath.Split('/')[-1]
    if ($RelPath -eq '.env') { return $true }  # added explicitly from the chosen source
    if ($RelPath -eq 'public/storage' -or $RelPath.StartsWith('public/storage/')) { return $true }
    if ($RelPath.StartsWith('.env.') -and $RelPath -ne '.env.example') { return $true }
    if ($RelPath -eq '.phpunit.result.cache') { return $true }
    if ($RelPath.StartsWith('database/') -and $name -like '*.sqlite*') { return $true }
    if ($RelPath.StartsWith('bootstrap/cache/') -and $name -like '*.php') { return $true }
    if ($RelPath.StartsWith('storage/framework/views/') -and $name -like '*.php') { return $true }
    if ($RelPath.StartsWith('storage/') -and $name -like '*.log') { return $true }
    foreach ($prefix in $ArtifactDirPrefixes) {
        if ($RelPath.StartsWith($prefix) -and $name -ne '.gitignore') { return $true }
    }
    return $false
}

$filesToZip = New-Object System.Collections.Generic.List[object]
$pendingDirs = New-Object System.Collections.Generic.Stack[string]
$pendingDirs.Push($ServerDir)
while ($pendingDirs.Count -gt 0) {
    $dir = $pendingDirs.Pop()
    foreach ($item in (Get-ChildItem -LiteralPath $dir -Force)) {
        if ($item.PSIsContainer) {
            if ($ExcludedDirNames -contains $item.Name) { continue }
            # Never follow directory links/junctions (e.g. public\storage).
            if ($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) { continue }
            $pendingDirs.Push($item.FullName)
        } else {
            if ($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) { continue }
            $rel = $item.FullName.Substring($ServerDir.Length).TrimStart('\', '/').Replace('\', '/')
            if (Test-Excluded $rel) { continue }
            $filesToZip.Add([PSCustomObject]@{ FullPath = $item.FullName; EntryName = "server/$rel" })
        }
    }
}
# The chosen .env (real one, or .env.example shipped as .env).
$filesToZip.Add([PSCustomObject]@{ FullPath = $EnvSource; EntryName = 'server/.env' })

# --- Zip with .NET ZipArchive ----------------------------------------------
if (Test-Path -LiteralPath $ZipPath) {
    Remove-Item -LiteralPath $ZipPath -Force
}
Write-Host "==> Creating $ZipName"

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$zipStream = [System.IO.File]::Open($ZipPath, [System.IO.FileMode]::CreateNew)
try {
    $archive = New-Object System.IO.Compression.ZipArchive(
        $zipStream,
        [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($file in $filesToZip) {
            $entry = $archive.CreateEntry(
                $file.EntryName,
                [System.IO.Compression.CompressionLevel]::Optimal)
            $entry.LastWriteTime = [System.IO.File]::GetLastWriteTime($file.FullPath)
            $entryStream = $entry.Open()
            try {
                $fileStream = [System.IO.File]::OpenRead($file.FullPath)
                try {
                    $fileStream.CopyTo($entryStream)
                } finally {
                    $fileStream.Dispose()
                }
            } finally {
                $entryStream.Dispose()
            }
        }
    } finally {
        $archive.Dispose()
    }
} finally {
    $zipStream.Dispose()
}

$zipInfo = Get-Item -LiteralPath $ZipPath
Write-Host "==> Done: $ZipName ($($zipInfo.Length) bytes, $($filesToZip.Count) files)"
Write-Host ""
Write-Host "Next steps (see server\README.md for the full cPanel guide):"
Write-Host "  1. Upload $ZipName in cPanel File Manager into the folder that holds server/, then extract it there."
Write-Host "  2. Run migrations in cPanel Terminal:  cd server && php artisan migrate --force"
Write-Host "  3. Check https://letsmarknow.riseup-asia.co/ and /api/v1/health"
Write-Host ""
Write-Host "**********************************************************************" -ForegroundColor Yellow
Write-Host "WARNING: DELETE THE ZIP after uploading/extracting it on cPanel, and" -ForegroundColor Yellow
Write-Host "delete your local copy when you no longer need it. The zip contains" -ForegroundColor Yellow
Write-Host "server\.env with production secrets (APP_KEY, database password)." -ForegroundColor Yellow
Write-Host "Never share it, never commit it to git." -ForegroundColor Yellow
Write-Host "**********************************************************************" -ForegroundColor Yellow
