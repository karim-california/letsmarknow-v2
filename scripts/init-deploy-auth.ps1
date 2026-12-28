# Generates a 256-bit deploy token for the protected self-update endpoint.
# Writes server/storage/app/deploy-auth.json (server-side SHA-256 hash only)
# and prints the plaintext token to set as LMN_DEPLOY_TOKEN in the local .env.

param(
    [switch]$Force
)

$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
$ServerAuthPath = Join-Path $Root 'server\storage\app\deploy-auth.json'

if ((-not $Force) -and (Test-Path $ServerAuthPath)) {
    throw "server\storage\app\deploy-auth.json already exists. Pass -Force to rotate the token."
}

$bytes = New-Object byte[] 32
$rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
$token = ([System.BitConverter]::ToString($bytes)).Replace('-', '').ToLowerInvariant()

$sha = [System.Security.Cryptography.SHA256]::Create()
try {
    $hashBytes = $sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($token))
    $tokenHash = ([System.BitConverter]::ToString($hashBytes)).Replace('-', '').ToLowerInvariant()
} finally {
    $sha.Dispose()
}

$dataDir = Split-Path -Parent $ServerAuthPath
if (-not (Test-Path $dataDir)) { New-Item -ItemType Directory -Path $dataDir -Force | Out-Null }

$serverObj = [ordered]@{
    token_sha256 = $tokenHash
    created_at   = (Get-Date).ToUniversalTime().ToString('o')
}

$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[System.IO.File]::WriteAllText($ServerAuthPath, ($serverObj | ConvertTo-Json) + "`n", $utf8NoBom)

Write-Host "Server hash written to: server\storage\app\deploy-auth.json"
Write-Host ""
Write-Host "Add this line to your .env file (gitignored):"
Write-Host "  LMN_DEPLOY_TOKEN=$token"
