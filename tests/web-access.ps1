param(
    [string]$BaseUrl = 'http://localhost:8100'
)

$ErrorActionPreference = 'Stop'
$probe = 'http-probe-' + [guid]::NewGuid().ToString('N') + '.txt'
$created = @()
try {
    foreach ($directory in @('app', 'config', 'database', 'scripts', 'storage', 'vendor')) {
        docker compose exec -T web sh -c "set -C; printf 'access check\n' > www/$directory/$probe"
        if ($LASTEXITCODE -ne 0) { throw "Could not create an access probe in $directory." }
        $created += $directory
        try {
            $response = Invoke-WebRequest -UseBasicParsing -Uri "$BaseUrl/$directory/$probe" -MaximumRedirection 0
            $status = [int]$response.StatusCode
        } catch {
            if (-not $_.Exception.Response) { throw }
            $status = [int]$_.Exception.Response.StatusCode
        }
        if ($status -ne 403) {
            throw "The $directory access check returned HTTP $status instead of 403."
        }
    }
    $asset = Invoke-WebRequest -UseBasicParsing -Uri "$BaseUrl/assets/build/app.js"
    if ($asset.StatusCode -ne 200 -or $asset.Content.Length -eq 0) {
        throw 'Public application assets must remain accessible.'
    }
    Write-Output 'Internal directories are protected and public assets are accessible.'
} finally {
    foreach ($directory in $created) {
        docker compose exec -T web rm -f -- "www/$directory/$probe"
        if ($LASTEXITCODE -ne 0) { Write-Warning "Could not remove the access probe in $directory." }
    }
}
