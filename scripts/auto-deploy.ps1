# 1-command self-update deploy script (bypasses cPanel login after initial bootstrap).
# Builds a FLAT zip (app contents at zip root); the endpoint extracts it over
# the letsmarknow/ folder on cPanel (document root letsmarknow/public).
# Reads LMN_DEPLOY_TOKEN from .env.local (gitignored, auto-written by
# deploy-cpanel on first build), then .env, or $env:LMN_DEPLOY_TOKEN.
# Root .env is tracked in this repo: never put the token there.

param(
    [string]$BaseUrl = '',
    [string]$Token = '',
    [switch]$SkipBuild,
    [switch]$VerifyOnly,
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
$ZipPath = Join-Path $Root 'letsmarknow-deploy.zip'
$EnvPaths = @((Join-Path $Root '.env.local'), (Join-Path $Root '.env'))

$dotEnv = @{}
foreach ($EnvPath in $EnvPaths) {
    if (-not (Test-Path -LiteralPath $EnvPath)) { continue }
    foreach ($rawLine in Get-Content -LiteralPath $EnvPath) {
        $line = $rawLine.Trim()
        if (-not $line -or $line.StartsWith('#') -or -not $line.Contains('=')) { continue }
        $pair = $line.Split('=', 2)
        $key = $pair[0].Trim()
        if (-not $dotEnv.ContainsKey($key)) {
            $dotEnv[$key] = $pair[1].Trim().Trim('"').Trim("'")
        }
    }
}

if ([string]::IsNullOrWhiteSpace($Token)) {
    if ($env:LMN_DEPLOY_TOKEN) { $Token = [string]$env:LMN_DEPLOY_TOKEN }
    elseif ($dotEnv.ContainsKey('LMN_DEPLOY_TOKEN')) { $Token = $dotEnv['LMN_DEPLOY_TOKEN'] }
}
if ([string]::IsNullOrWhiteSpace($BaseUrl)) {
    if ($env:LMN_DEPLOY_URL) { $BaseUrl = [string]$env:LMN_DEPLOY_URL }
    elseif ($dotEnv.ContainsKey('LMN_DEPLOY_URL')) { $BaseUrl = $dotEnv['LMN_DEPLOY_URL'] }
    else { $BaseUrl = 'https://letsmarknow.riseup-asia.co' }
}
if ([string]::IsNullOrWhiteSpace($Token)) {
    throw "Missing LMN_DEPLOY_TOKEN in .env.local/.env or environment. Run .\deploy-cpanel.ps1 once to auto-generate it."
}

$endpoint = $BaseUrl.TrimEnd('/') + '/api/v1/system/self-update'

if ($VerifyOnly) {
    if ($DryRun) {
        Write-Host "[DRY-RUN] GET $endpoint"
        exit 0
    }
    & curl.exe -sS -f -H "Authorization: Bearer $Token" $endpoint
    exit $LASTEXITCODE
}

if (-not $SkipBuild) {
    Write-Host "[1/2] Building flat letsmarknow-deploy.zip..."
    Push-Location $Root
    try {
        & powershell -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot '..\deploy-cpanel.ps1') -Flat -SkipEnv -Output letsmarknow-deploy.zip
        $buildExit = $LASTEXITCODE
    } finally {
        Pop-Location
    }
    if ($buildExit -ne 0) { exit $buildExit }
}

if (-not (Test-Path $ZipPath)) {
    throw "Missing zip package: $ZipPath"
}

if ($DryRun) {
    Write-Host "[DRY-RUN] POST $endpoint with $ZipPath"
    exit 0
}

Write-Host "[2/2] Uploading self-update to $endpoint..."
& curl.exe -sS -f -X POST -H "Authorization: Bearer $Token" -F "package=@$ZipPath" $endpoint
exit $LASTEXITCODE
