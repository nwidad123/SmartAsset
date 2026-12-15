$ErrorActionPreference = 'Stop'
Push-Location (Split-Path -Parent $PSScriptRoot)
function Invoke-SmartDocker {
    & docker @args
    if ($LASTEXITCODE -ne 0) { throw 'Docker step failed. See output above.' }
}
try {
    if (!(Test-Path .env)) {
        $a = [guid]::NewGuid().ToString('N')
        $b = [guid]::NewGuid().ToString('N')
        Set-Content -Path .env -Encoding ascii -Value @("POSTGRES_PASSWORD=$a", "DB_PASSWORD=$b")
    }
    Invoke-SmartDocker compose config --quiet
    Invoke-SmartDocker compose up -d --build --wait --wait-timeout 180
    Invoke-SmartDocker compose exec -T app-processor id
    Invoke-SmartDocker compose exec -T app-processor php /opt/tests/authenticator.php /var/www/html/GoogleAuthenticator.php
    Invoke-SmartDocker compose exec -T app-processor php /opt/tests/smoke.php http://127.0.0.1:8080
    Invoke-SmartDocker compose exec -T app-processor php /opt/tests/access.php
    Write-Host 'PASS: Local account checks complete. App http://localhost:8090  Mail http://localhost:8025' -ForegroundColor Green
} finally { Pop-Location }
