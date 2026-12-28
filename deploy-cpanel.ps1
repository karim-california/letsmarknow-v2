# Build a cPanel deploy zip for the LetsMarkNow Laravel + Inertia server.
#
# Usage (Windows PowerShell 5.1):
#   .\deploy-cpanel.ps1                      # composer install --no-dev + npm build + zip
#   .\deploy-cpanel.ps1 -SkipBuild           # zip only (vendor\ and public\build must exist)
#   .\deploy-cpanel.ps1 -AllowExampleEnv     # if server\.env is missing, ship .env.example as .env
#   .\deploy-cpanel.ps1 -Flat                # server contents at zip root (app/, public/,
#                                            # vendor/, artisan, version.json, ...), no server/ prefix
#   .\deploy-cpanel.ps1 -SkipEnv             # no .env in the zip at all (auto-deploy;
#                                            # the .env already on the server stays untouched)
#   .\deploy-cpanel.ps1 -IncludeBootstrapAuth
#                                            # also ship storage/app/deploy-auth.json
#                                            # (hash only; fails if that file is missing)
#   .\deploy-cpanel.ps1 -Output <name-or-path>
#                                            # zip filename (repo root) or path override
#
# Default output: letsmarknow-cpanel-<DD-MMM-YY>.zip in the repo root.
# Unzipping it creates ONE folder, letsmarknow/, holding the complete app
# (app/, public/, vendor/, artisan, .env, database/migrations, version.json,
# public/build). Upload it to your cPanel home folder, extract it there,
# and point the subdomain document root at letsmarknow/public. Pending
# migrations run automatically on the first request - no Terminal step.
# With -Flat, the app contents sit at the zip root for the self-update
# endpoint, which extracts them over the letsmarknow/ folder on the server.
# The auto-deploy combination is: -Flat -SkipEnv
#
# Excluded: node_modules, database\*.sqlite*, storage logs/cache/sessions
# (plus compiled views, testing and inertia-devtools artifacts), tests, .git,
# bootstrap\cache\*.php, .phpunit.result.cache, .env.* backups (except
# .env.example), storage\app\deploy-auth.json (unless
# -IncludeBootstrapAuth), and the public\storage link (recreate with
# "php artisan storage:link" on the server if ever needed).
# This file must stay pure ASCII (PowerShell 5.1 reads it as ANSI).
#
# Uses .NET System.IO.Compression.ZipArchive (not Compress-Archive, which is
# slow and unreliable on the thousands of files in vendor\).
[CmdletBinding()]
param(
    [switch]$SkipBuild,
    [switch]$AllowExampleEnv,
    [switch]$Flat,
    [switch]$IncludeBootstrapAuth,
    [switch]$SkipEnv,
    [string]$Output
)

$ErrorActionPreference = 'Stop'

function Fail([string]$Message) {
    Write-Host "ERROR: $Message" -ForegroundColor Red
    exit 1
}

if ($SkipEnv -and $AllowExampleEnv) {
    Fail "-SkipEnv and -AllowExampleEnv cannot be combined."
}

$RepoRoot = $PSScriptRoot
if ([string]::IsNullOrEmpty($RepoRoot)) { $RepoRoot = (Get-Location).Path }
$ServerDir = Join-Path $RepoRoot 'server'
$DateTag = (Get-Date).ToString('dd-MMM-yy', [System.Globalization.CultureInfo]::InvariantCulture)
$ZipName = "letsmarknow-cpanel-$DateTag.zip"
$ZipPath = Join-Path $RepoRoot $ZipName
if (-not [string]::IsNullOrEmpty($Output)) {
    if ([System.IO.Path]::IsPathRooted($Output)) {
        $ZipPath = $Output                       # absolute path, as given
    } elseif ($Output.Contains('\') -or $Output.Contains('/')) {
        $ZipPath = Join-Path (Get-Location).Path $Output   # relative path, from the caller
    } else {
        $ZipPath = Join-Path $RepoRoot $Output   # bare filename, in the repo root
    }
    $ZipName = Split-Path -Leaf $ZipPath
    if ([string]::IsNullOrEmpty($ZipName)) {
        Fail "-Output needs a filename or path, not a folder: $Output"
    }
}

# Zip entry prefix: default wraps everything in one letsmarknow/ folder,
# -Flat puts the app contents (app/, public/, vendor/, artisan,
# version.json, ...) at zip root for the self-update endpoint.
if ($Flat) { $EntryPrefix = '' } else { $EntryPrefix = 'letsmarknow/' }
$DeployAuthPath = Join-Path $ServerDir 'storage\app\deploy-auth.json'

if (-not (Test-Path -LiteralPath $ServerDir -PathType Container)) {
    Fail "server folder not found at $ServerDir"
}
if (-not (Test-Path -LiteralPath (Join-Path $ServerDir 'composer.json'))) {
    Fail "server\composer.json not found - is this the letsmarknow-v2 repo root?"
}
if (-not (Test-Path -LiteralPath (Join-Path $ServerDir 'package.json'))) {
    Fail "server\package.json not found - is this the letsmarknow-v2 repo root?"
}

# --- Bootstrap auth (only when explicitly asked) ---------------------------
# storage\app\deploy-auth.json holds a hash only, never a plain token. It is
# excluded from every zip unless -IncludeBootstrapAuth is passed.
if ($IncludeBootstrapAuth -and -not (Test-Path -LiteralPath $DeployAuthPath)) {
    Fail "-IncludeBootstrapAuth was passed but server\storage\app\deploy-auth.json is missing. Create it first (hash only), or drop the switch."
}

# --- Decide which .env goes into the zip -----------------------------------
$EnvPath = Join-Path $ServerDir '.env'
$EnvExamplePath = Join-Path $ServerDir '.env.example'
$EnvSource = $null
$EnvIsExample = $false
if ($SkipEnv) {
    Write-Host "==> -SkipEnv: no .env will be put in the zip (auto-deploy; the .env already on the server stays untouched)"
} elseif (Test-Path -LiteralPath $EnvPath) {
    $EnvSource = $EnvPath
} elseif ($AllowExampleEnv) {
    if (-not (Test-Path -LiteralPath $EnvExamplePath)) {
        Fail "server\.env is missing and server\.env.example does not exist either."
    }
    $EnvSource = $EnvExamplePath
    $EnvIsExample = $true
    Write-Host "WARNING: server\.env is missing; shipping server\.env.example as ${EntryPrefix}.env (-AllowExampleEnv)." -ForegroundColor Yellow
    Write-Host "         That file is NOT production-ready: set APP_KEY, APP_URL and the MySQL"
    Write-Host "         DB_* values in letsmarknow/.env on cPanel, then open the site."
} else {
    Fail "server\.env is missing. Create a production-ready server\.env first (see server\README.md), or re-run with -AllowExampleEnv to ship .env.example as a placeholder."
}

# Sanity-warn (never fail) if a real .env does not look production-ready.
# Only non-secret keys are inspected, and their values are never printed.
if (-not $SkipEnv -and -not $EnvIsExample) {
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
    if ($RelPath -eq 'storage/app/deploy-auth.json') { return $true }  # added explicitly only with -IncludeBootstrapAuth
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
            $filesToZip.Add([PSCustomObject]@{ FullPath = $item.FullName; EntryName = "$EntryPrefix$rel" })
        }
    }
}
# The chosen .env (real one, or .env.example shipped as .env).
# -SkipEnv ships no .env at all.
if (-not $SkipEnv) {
    $filesToZip.Add([PSCustomObject]@{ FullPath = $EnvSource; EntryName = "${EntryPrefix}.env" })
}
# Bootstrap auth hash, only when explicitly asked.
if ($IncludeBootstrapAuth) {
    $filesToZip.Add([PSCustomObject]@{ FullPath = $DeployAuthPath; EntryName = "${EntryPrefix}storage/app/deploy-auth.json" })
}

# --- Zip with .NET ZipArchive ----------------------------------------------
if (Test-Path -LiteralPath $ZipPath) {
    Remove-Item -LiteralPath $ZipPath -Force
}
Write-Host "==> Creating $ZipPath"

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
if ($Flat) {
    Write-Host "  Flat zip: the app contents (app/, public/, vendor/, artisan) are"
    Write-Host "  at the zip root, with no letsmarknow/ wrapper."
    if ($SkipEnv) {
        Write-Host "  1. This is the auto-deploy zip: it contains no .env, so the .env"
        Write-Host "     already on the server stays untouched. Feed it to the"
        Write-Host "     self-update endpoint (scripts\auto-deploy.ps1 does that), or"
        Write-Host "     upload it in cPanel File Manager into the letsmarknow/"
        Write-Host "     folder and extract it there."
    } else {
        Write-Host "  1. Upload $ZipName in cPanel File Manager into the letsmarknow/"
        Write-Host "     folder, then extract it there (document root: letsmarknow/public)."
    }
    Write-Host "  2. Open the site once: pending migrations run automatically on"
    Write-Host "     the first request. No Terminal step needed."
} else {
    if ($SkipEnv) {
        Write-Host "  This zip contains no .env, so the letsmarknow/.env already on"
        Write-Host "  cPanel stays untouched when you extract over it."
    }
    Write-Host "  1. Upload $ZipName in cPanel File Manager into your home folder"
    Write-Host "     (the one that holds public_html), then extract it there."
    Write-Host "     Unzipping creates one folder: letsmarknow/ with everything inside."
    Write-Host "  2. Point the subdomain document root at letsmarknow/public."
    Write-Host "  3. Open the site once: pending migrations run automatically on"
    Write-Host "     the first request. No Terminal step needed."
}
Write-Host "  Check https://letsmarknow.riseup-asia.co/ and /api/v1/health"
Write-Host ""
Write-Host "**********************************************************************" -ForegroundColor Yellow
if ($SkipEnv -and -not $IncludeBootstrapAuth) {
    Write-Host "NOTE: this zip contains no .env and no deploy-auth file, so it holds" -ForegroundColor Yellow
    Write-Host "no production secrets. Still never commit it to git." -ForegroundColor Yellow
} elseif ($SkipEnv) {
    Write-Host "WARNING: DELETE THE ZIP after using it on cPanel, and delete your" -ForegroundColor Yellow
    Write-Host "local copy when you no longer need it. It contains no .env, but it" -ForegroundColor Yellow
    Write-Host "does contain ${EntryPrefix}storage/app/deploy-auth.json (bootstrap" -ForegroundColor Yellow
    Write-Host "auth hash). Never share it, never commit it to git." -ForegroundColor Yellow
} elseif ($EnvIsExample) {
    Write-Host "WARNING: this zip ships .env.example as ${EntryPrefix}.env - a" -ForegroundColor Yellow
    Write-Host "placeholder with no production secrets, and NOT production-ready." -ForegroundColor Yellow
    Write-Host "Set APP_KEY, APP_URL and the MySQL DB_* values on cPanel before" -ForegroundColor Yellow
    Write-Host "opening the site. Delete the zip after extracting it; never" -ForegroundColor Yellow
    Write-Host "commit it to git." -ForegroundColor Yellow
    if ($IncludeBootstrapAuth) {
        Write-Host "It also contains ${EntryPrefix}storage/app/deploy-auth.json" -ForegroundColor Yellow
        Write-Host "(bootstrap auth hash): never share it." -ForegroundColor Yellow
    }
} else {
    Write-Host "WARNING: DELETE THE ZIP after uploading/extracting it on cPanel, and" -ForegroundColor Yellow
    Write-Host "delete your local copy when you no longer need it. The zip contains" -ForegroundColor Yellow
    Write-Host "${EntryPrefix}.env with production secrets (APP_KEY, database password)." -ForegroundColor Yellow
    if ($IncludeBootstrapAuth) {
        Write-Host "It also contains ${EntryPrefix}storage/app/deploy-auth.json" -ForegroundColor Yellow
        Write-Host "(bootstrap auth hash)." -ForegroundColor Yellow
    }
    Write-Host "Never share it, never commit it to git." -ForegroundColor Yellow
}
Write-Host "**********************************************************************" -ForegroundColor Yellow
