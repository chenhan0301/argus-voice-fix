[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
$ProjectRoot = Split-Path -Parent $PSScriptRoot
$EnvFile = Join-Path $ProjectRoot '.env'
$ComposeFile = Join-Path $ProjectRoot 'docker/compose.yml'
function Invoke-ArgusCompose {
    param([string[]]$ComposeArgs)
    & docker compose --env-file $EnvFile -f $ComposeFile @ComposeArgs
    if ($LASTEXITCODE -ne 0) { throw ('Compose operation failed: ' + ($ComposeArgs -join ' ')) }
}
Invoke-ArgusCompose @('config', '--quiet')
$reviewImage = & docker image inspect argus-voice-review:20261211 --format '{{.Id}}'
if ($LASTEXITCODE -ne 0 -or $reviewImage.Trim() -ne 'sha256:db4183f8a6d7db7a5f37d9ce754e164ed475d7127002c6668b5e443b4272180b') {
    throw 'The tested voice image is unavailable or changed. Refusing an unverified image.'
}
& docker tag argus-voice-review:20261211 argus-platform-voice:latest
if ($LASTEXITCODE -ne 0) { throw 'Cannot tag tested voice image' }
Invoke-ArgusCompose @('up', '-d', '--no-build', '--no-deps', 'voice')
$voiceId = & docker compose --env-file $EnvFile -f $ComposeFile ps -q voice
if ($LASTEXITCODE -ne 0 -or -not $voiceId) { throw 'Voice container not found' }
$healthy = $false
for ($attempt = 0; $attempt -lt 25; $attempt++) {
    $health = & docker inspect $voiceId --format '{{.State.Health.Status}}'
    if ($health.Trim() -eq 'healthy') { $healthy = $true; break }
    Start-Sleep -Seconds 2
}
if (-not $healthy) { throw 'Voice service did not become healthy; application containers were not restarted' }
Invoke-ArgusCompose @('up', '-d', '--no-build', '--no-deps', 'app', 'queue', 'scheduler')
Invoke-ArgusCompose @('exec', '-T', 'app', 'php', 'artisan', 'config:clear')
Invoke-ArgusCompose @('exec', '-T', 'app', 'php', 'artisan', 'view:clear')
Write-Output 'Voice service healthy. Application environment refreshed. Database and nginx were not recreated.'
