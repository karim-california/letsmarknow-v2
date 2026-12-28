# Build a cPanel deploy zip for the LetsMarkNow Laravel server + old web UI.
# Visitors see the old src/web SPA at /web/* (/ redirects there); the
# Inertia pages are no longer routed and are not built for deploy.
#
# Usage (Windows PowerShell 5.1):
#   .\deploy-cpanel.ps1                      # FULLY AUTOMATED first deploy: auto-creates
#                                            # production server\.env (SQLite) and the deploy
#                                            # token if missing, then build + zip
#   .\deploy-cpanel.ps1 -AutoEnv             # regenerate automated SQLite server\.env
#                                            # (old one backed up to server\.env.bak-<date>)
#   .\deploy-cpanel.ps1 -SkipBuild           # zip only (vendor\ and
#                                            # server\public\webapp\index.html must exist)
#   .\deploy-cpanel.ps1 -AllowExampleEnv     # legacy: ship .env.example as .env (not automated)
#   .\deploy-cpanel.ps1 -Flat                # server contents at zip root (app/, public/,
#                                            # vendor/, artisan, version.json, ...), no server/ prefix
#   .\deploy-cpanel.ps1 -SkipEnv             # no .env in the zip at all (auto-deploy;
#                                            # the .env already on the server stays untouched)
#   .\deploy-cpanel.ps1 -IncludeBootstrapAuth
#                                            # also ship storage/app/deploy-auth.json
#                                            # (hash only; auto-created if missing).
#                                            # Plain non-flat builds auto-include it on the
#                                            # first build only; later builds skip it.
#   .\deploy-cpanel.ps1 -Output <name-or-path>
#                                            # zip filename (repo root) or path override
#
# Default output: letsmarknow-cpanel-<DD-MMM-YY>.zip in the repo root.
# Unzipping it creates ONE folder, letsmarknow/, holding the complete app
# (app/, public/, vendor/, artisan, .env, database/migrations, version.json,
# public/webapp). Upload it to your cPanel home folder, extract it there,
# and point the subdomain document root at letsmarknow/public. Pending
# migrations run automatically on the first request - no Terminal step.
# With -Flat, the app contents sit at the zip root for the self-update
# endpoint, which extracts them over the letsmarknow/ folder on the server.
# The auto-deploy combination is: -Flat -SkipEnv
#
# Build (unless -SkipBuild): composer install --no-dev in server\, then
# the old web UI from the repo root - VITE_API_URL=/api/v1 npm run
# build:web (same-origin API; the Google client id still comes from the
# root .env as today) - and dist\web is copied into server\public\webapp\
# (stale webapp cleaned first, manifest.json removed if present), so both
# the manual letsmarknow/ zip and the -Flat auto-deploy zip include
# public/webapp/**. The server Inertia build (server npm run build) is
# dropped: nothing served needs public\build any more.
#
# Excluded: node_modules, database\*.sqlite*, storage logs/cache/sessions
# (plus compiled views, testing and inertia-devtools artifacts), tests, .git,
# bootstrap\cache\*.php, .phpunit.result.cache, .env.* backups (except
# .env.example), storage\app\deploy-auth.json (unless bootstrap auth is
# included), any stale public\build (old Inertia assets, not shipped),
# public\webapp\manifest.json, and the public\storage link (recreate with
# "php artisan storage:link" on the server if ever needed).
# This file must stay pure ASCII (PowerShell 5.1 reads it as ANSI).
#
# Uses .NET System.IO.Compression.ZipArchive (not Compress-Archive, which is
# slow and unreliable on the thousands of files in vendor\).
[CmdletBinding()]
param(
    [switch]$AutoEnv,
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
if ($SkipEnv -and $AutoEnv) {
    Fail "-SkipEnv and -AutoEnv cannot be combined."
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
if (-not (Test-Path -LiteralPath (Join-Path $RepoRoot 'package.json'))) {
    Fail "package.json not found at the repo root - is this the letsmarknow-v2 repo root? (the old web UI builds from there)"
}

# --- Automated first-deploy setup -------------------------------------------
# Plain ".\deploy-cpanel.ps1" does everything: production server\.env
# (SQLite, random APP_KEY) and the deploy token are auto-created when
# missing, so the zip works after extract + document root + open site.
# No MySQL creation, no manual .env editing, no init-deploy-auth step.
$EnvPath = Join-Path $ServerDir '.env'
$EnvExamplePath = Join-Path $ServerDir '.env.example'
$RootEnvLocalPath = Join-Path $RepoRoot '.env.local'
$Utf8NoBom = New-Object System.Text.UTF8Encoding($false)

function Get-EnvValues([string]$Path) {
    $values = @{}
    if (Test-Path -LiteralPath $Path) {
        foreach ($line in (Get-Content -LiteralPath $Path)) {
            if ($line -match '^\s*([A-Za-z_][A-Za-z0-9_]*)=(.*)$') {
                $values[$Matches[1]] = $Matches[2].Trim()
            }
        }
    }
    return $values
}

function New-RandomBytes([int]$Count) {
    $bytes = New-Object byte[] $Count
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    return $bytes
}

function Backup-ServerEnv {
    if (-not (Test-Path -LiteralPath $EnvPath)) { return }
    $backup = Join-Path $ServerDir ".env.bak-$DateTag"
    $n = 2
    while (Test-Path -LiteralPath $backup) {
        $backup = Join-Path $ServerDir ".env.bak-$DateTag-$n"
        $n++
    }
    Copy-Item -LiteralPath $EnvPath -Destination $backup
    Write-Host "==> Backed up existing server\.env to server\$(Split-Path -Leaf $backup) (local only, never in the zip)"
}

function New-AutomatedEnv {
    # Persist as server\.env so later builds reuse the same APP_KEY.
    $appKey = 'base64:' + [System.Convert]::ToBase64String((New-RandomBytes 32))
    $lines = @(
        'APP_NAME=LetsMarkNow'
        'APP_ENV=production'
        "APP_KEY=$appKey"
        'APP_DEBUG=false'
        'APP_URL=https://letsmarknow.riseup-asia.co'
        ''
        'APP_LOCALE=en'
        'APP_FALLBACK_LOCALE=en'
        'APP_FAKER_LOCALE=en_US'
        ''
        '# Pending migrations run automatically on first request (no Terminal step).'
        'AUTO_MIGRATE=true'
        ''
        '# Default demo user seeded on first request, old web UI login (/web/login) prefilled.'
        '# PUBLIC default login: change its password or set false before real users.'
        'DEMO_USER_ENABLED=true'
        ''
        'APP_MAINTENANCE_DRIVER=file'
        'BCRYPT_ROUNDS=12'
        ''
        'LOG_CHANNEL=stack'
        'LOG_STACK=single'
        'LOG_DEPRECATIONS_CHANNEL=null'
        'LOG_LEVEL=warning'
        ''
        '# Automated default: SQLite file inside the app, auto-created on first'
        '# request. No MySQL database needs to be created by hand.'
        'DB_CONNECTION=sqlite'
        '# Optional MySQL override (create database/user in cPanel first):'
        '# DB_CONNECTION=mysql'
        '# DB_HOST=127.0.0.1'
        '# DB_PORT=3306'
        '# DB_DATABASE=cpaneluser_letsmarknow'
        '# DB_USERNAME=cpaneluser_letsmarknow'
        '# DB_PASSWORD='
        ''
        'SESSION_DRIVER=file'
        'SESSION_LIFETIME=120'
        'SESSION_ENCRYPT=false'
        'SESSION_PATH=/'
        'SESSION_DOMAIN=null'
        ''
        'BROADCAST_CONNECTION=log'
        'FILESYSTEM_DISK=local'
        'QUEUE_CONNECTION=sync'
        'CACHE_STORE=file'
        ''
        'MAIL_MAILER=log'
        'MAIL_FROM_ADDRESS="hello@example.com"'
        'MAIL_FROM_NAME="${APP_NAME}"'
        ''
        'VITE_APP_NAME="${APP_NAME}"'
        ''
        '# Google sign-in (ID token audience). Leave empty to disable; endpoint fails closed.'
        'GOOGLE_CLIENT_ID='
        '# Billing provider is not configured yet (checkout returns 503 provider_not_configured).'
        'BILLING_PROVIDER='
    )
    [System.IO.File]::WriteAllText($EnvPath, ($lines -join "`n") + "`n", $Utf8NoBom)
    Write-Host "==> Auto-generated production server\.env (SQLite, random APP_KEY, APP_URL=https://letsmarknow.riseup-asia.co)"
    Write-Host "    Saved as server\.env so later builds reuse the same APP_KEY. Never commit it."
}

function Test-EnvPlaceholder {
    # Example/placeholder .env: no APP_KEY, localhost/example URL, or
    # placeholder database name. Such a file can never work in production.
    if (-not (Test-Path -LiteralPath $EnvPath)) { return $true }
    $values = Get-EnvValues $EnvPath
    if ([string]::IsNullOrEmpty($values['APP_KEY'])) { return $true }
    $url = $values['APP_URL']
    if ([string]::IsNullOrEmpty($url) -or $url -like '*localhost*' -or $url -like '*example.com*') { return $true }
    $db = $values['DB_DATABASE']
    if ($db -like 'cpaneluser_*' -or $db -like 'USER_*' -or $db -like 'your_*' -or $db -like 'placeholder*') { return $true }
    return $false
}

function Initialize-DeployAuth {
    # Same as scripts\init-deploy-auth.ps1, plus saving the token to the
    # repo-root .env.local (gitignored; root .env is tracked in this repo,
    # so the token must never go there). Token printed once, here.
    $token = ([System.BitConverter]::ToString((New-RandomBytes 32))).Replace('-', '').ToLowerInvariant()
    $sha = [System.Security.Cryptography.SHA256]::Create()
    try {
        $hashBytes = $sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($token))
        $tokenHash = ([System.BitConverter]::ToString($hashBytes)).Replace('-', '').ToLowerInvariant()
    } finally {
        $sha.Dispose()
    }
    $dataDir = Split-Path -Parent $DeployAuthPath
    if (-not (Test-Path -LiteralPath $dataDir)) {
        New-Item -ItemType Directory -Path $dataDir -Force | Out-Null
    }
    $authObj = [ordered]@{
        token_sha256 = $tokenHash
        created_at   = (Get-Date).ToUniversalTime().ToString('o')
    }
    [System.IO.File]::WriteAllText($DeployAuthPath, ($authObj | ConvertTo-Json) + "`n", $Utf8NoBom)
    $keptLines = @()
    if (Test-Path -LiteralPath $RootEnvLocalPath) {
        $keptLines = @(Get-Content -LiteralPath $RootEnvLocalPath | Where-Object { $_ -notmatch '^\s*LMN_DEPLOY_TOKEN=' })
    }
    $keptLines += "LMN_DEPLOY_TOKEN=$token"
    [System.IO.File]::WriteAllText($RootEnvLocalPath, ($keptLines -join "`n") + "`n", $Utf8NoBom)
    Write-Host "==> Auto-generated deploy token (first build):"
    Write-Host "      LMN_DEPLOY_TOKEN=$token"
    Write-Host "    Saved to repo-root .env.local (gitignored); hash in server\storage\app\deploy-auth.json."
    Write-Host "    Keep it secret, never commit it. Later deploys: .\scripts\auto-deploy.ps1"
}

# Bootstrap auth: explicit switch always ships it (auto-creating if missing);
# plain non-flat builds auto-create + ship it on the first build only.
# Flat auto-deploy zips never carry it (the endpoint preserves the live one).
if ((-not (Test-Path -LiteralPath $DeployAuthPath)) -and ($IncludeBootstrapAuth -or -not $Flat)) {
    Initialize-DeployAuth
    $IncludeBootstrapAuth = $true
}

# --- Decide which .env goes into the zip -----------------------------------
$EnvSource = $null
$EnvIsExample = $false
if ($SkipEnv) {
    Write-Host "==> -SkipEnv: no .env will be put in the zip (auto-deploy; the .env already on the server stays untouched)"
} elseif ($AutoEnv) {
    Backup-ServerEnv
    New-AutomatedEnv
    $EnvSource = $EnvPath
} elseif ($AllowExampleEnv -and -not (Test-Path -LiteralPath $EnvPath)) {
    if (-not (Test-Path -LiteralPath $EnvExamplePath)) {
        Fail "server\.env is missing and server\.env.example does not exist either."
    }
    $EnvSource = $EnvExamplePath
    $EnvIsExample = $true
    Write-Host "WARNING: shipping server\.env.example as ${EntryPrefix}.env (-AllowExampleEnv, legacy)." -ForegroundColor Yellow
    Write-Host "         Prefer plain .\deploy-cpanel.ps1: it auto-generates a working production .env."
} elseif (-not (Test-Path -LiteralPath $EnvPath)) {
    New-AutomatedEnv
    $EnvSource = $EnvPath
} elseif (Test-EnvPlaceholder) {
    Write-Host "==> server\.env is still an example/placeholder; replacing it with an automated production .env"
    Backup-ServerEnv
    New-AutomatedEnv
    $EnvSource = $EnvPath
} else {
    $EnvSource = $EnvPath
}

# Sanity-warn (never fail) if a real .env does not look production-ready.
# Only non-secret keys are inspected, and their values are never printed.
if (-not $SkipEnv -and -not $EnvIsExample) {
    $envValues = Get-EnvValues $EnvPath
    if ($envValues['APP_ENV'] -ne 'production') {
        Write-Host "WARNING: server\.env APP_ENV is not 'production'." -ForegroundColor Yellow
    }
    if ($envValues['APP_DEBUG'] -ne 'false') {
        Write-Host "WARNING: server\.env APP_DEBUG is not 'false'." -ForegroundColor Yellow
    }
    if ($envValues['DB_CONNECTION'] -eq 'mysql') {
        Write-Host "NOTE: server\.env uses MySQL, so that database/user must already exist in cPanel." -ForegroundColor Yellow
        Write-Host "      For fully automated SQLite instead, re-run with -AutoEnv (old .env is backed up)."
    }
}

# --- Build ------------------------------------------------------------------
# composer install for the Laravel server, then the OLD web UI (src/web)
# from the repo root. The server Inertia build is dropped: visitors get
# the old SPA at /web/* and nothing served needs public\build.
function Invoke-Checked([string]$FileName, [string[]]$Arguments, [string]$Where) {
    Write-Host "==> $FileName $($Arguments -join ' ') (in $Where)"
    & $FileName @Arguments
    if ($LASTEXITCODE -ne 0) {
        Fail "$FileName $($Arguments -join ' ') failed with exit code $LASTEXITCODE"
    }
}

$WebAppDir = Join-Path $ServerDir 'public\webapp'
if (-not $SkipBuild) {
    Push-Location $ServerDir
    try {
        Invoke-Checked 'composer' @('install', '--no-dev', '--optimize-autoloader', '--no-interaction') 'server\'
    } finally {
        Pop-Location
    }
    Push-Location $RepoRoot
    try {
        if (-not (Test-Path -LiteralPath (Join-Path $RepoRoot 'node_modules') -PathType Container)) {
            Write-Host "==> root node_modules missing: installing root dependencies first"
            if (Test-Path -LiteralPath (Join-Path $RepoRoot 'package-lock.json')) {
                Invoke-Checked 'npm' @('ci') 'repo root'
            } else {
                Invoke-Checked 'npm' @('install') 'repo root'
            }
        }
        # Same-origin API for the deployed SPA, whatever VITE_API_URL the
        # root .env holds for the extension. Other root .env values (e.g.
        # the Google client id) are still picked up by Vite as today.
        Write-Host "==> VITE_API_URL=/api/v1 npm run build:web (in repo root, old src/web UI)"
        $previousViteApiUrl = $env:VITE_API_URL
        $env:VITE_API_URL = '/api/v1'
        try {
            & npm run build:web
            if ($LASTEXITCODE -ne 0) {
                Fail "npm run build:web failed with exit code $LASTEXITCODE"
            }
        } finally {
            if ($null -eq $previousViteApiUrl) {
                Remove-Item Env:\VITE_API_URL -ErrorAction SilentlyContinue
            } else {
                $env:VITE_API_URL = $previousViteApiUrl
            }
        }
    } finally {
        Pop-Location
    }
    $DistWebDir = Join-Path $RepoRoot 'dist\web'
    if (-not (Test-Path -LiteralPath (Join-Path $DistWebDir 'index.html'))) {
        Fail "dist\web\index.html is missing after npm run build:web - the old web UI build did not produce dist\web."
    }
    Write-Host "==> Copying dist\web into server\public\webapp\ (cleaning stale webapp first)"
    if (Test-Path -LiteralPath $WebAppDir) {
        Remove-Item -LiteralPath $WebAppDir -Recurse -Force
    }
    New-Item -ItemType Directory -Path $WebAppDir -Force | Out-Null
    foreach ($item in (Get-ChildItem -LiteralPath $DistWebDir -Force)) {
        Copy-Item -LiteralPath $item.FullName -Destination $WebAppDir -Recurse -Force
    }
    # Extension manifest must never ship in the web app (webCleanPlugin
    # already removes it from dist\web; this is belt-and-braces).
    $webAppManifest = Join-Path $WebAppDir 'manifest.json'
    if (Test-Path -LiteralPath $webAppManifest) {
        Remove-Item -LiteralPath $webAppManifest -Force
    }
} else {
    Write-Host "==> -SkipBuild: not running composer install or the old web UI build"
}

if (-not (Test-Path -LiteralPath (Join-Path $ServerDir 'vendor\autoload.php'))) {
    Fail "server\vendor\autoload.php is missing. Run without -SkipBuild so composer install --no-dev runs first."
}
if (-not (Test-Path -LiteralPath (Join-Path $WebAppDir 'index.html'))) {
    if ($SkipBuild) {
        Fail "-SkipBuild: server\public\webapp\index.html is missing, so the zip would ship without the old web UI. Run without -SkipBuild so VITE_API_URL=/api/v1 npm run build:web runs and dist\web is copied into server\public\webapp\ first."
    }
    Fail "server\public\webapp\index.html is missing after the old web UI build/copy step."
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
    if ($RelPath -eq 'public/build' -or $RelPath.StartsWith('public/build/')) { return $true }  # stale Inertia assets; visitors get public/webapp instead
    if ($RelPath -eq 'public/webapp/manifest.json') { return $true }  # extension manifest must never ship in the web app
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
        Write-Host "     folder and extract it there. The endpoint preserves .env,"
        Write-Host "     storage/ and SQLite, and extracts public/webapp/ over the"
        Write-Host "     live one; stale hashed webapp assets may remain (the"
        Write-Host "     endpoint cannot delete files) - harmless, the new"
        Write-Host "     index.html references the new hashes."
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
    Write-Host "  3. Open the site once: the SQLite database file is auto-created"
    Write-Host "     and migrations run automatically on the first request."
    Write-Host "     No MySQL creation, no .env editing, no Terminal step."
}
Write-Host "  Check https://letsmarknow.riseup-asia.co/ (redirects to the old web UI"
Write-Host "  at /web/*) and /api/v1/health"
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
    Write-Host "Rebuild with plain .\deploy-cpanel.ps1 for an automated .env instead." -ForegroundColor Yellow
    Write-Host "Delete the zip after extracting it; never commit it to git." -ForegroundColor Yellow
    if ($IncludeBootstrapAuth) {
        Write-Host "It also contains ${EntryPrefix}storage/app/deploy-auth.json" -ForegroundColor Yellow
        Write-Host "(bootstrap auth hash): never share it." -ForegroundColor Yellow
    }
} else {
    Write-Host "WARNING: DELETE THE ZIP after uploading/extracting it on cPanel, and" -ForegroundColor Yellow
    Write-Host "delete your local copy when you no longer need it. The zip contains" -ForegroundColor Yellow
    Write-Host "${EntryPrefix}.env with production secrets (APP_KEY)." -ForegroundColor Yellow
    if ($IncludeBootstrapAuth) {
        Write-Host "It also contains ${EntryPrefix}storage/app/deploy-auth.json" -ForegroundColor Yellow
        Write-Host "(bootstrap auth hash)." -ForegroundColor Yellow
    }
    Write-Host "Never share it, never commit it to git." -ForegroundColor Yellow
}
Write-Host "**********************************************************************" -ForegroundColor Yellow
