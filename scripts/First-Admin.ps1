$ErrorActionPreference = 'Stop'
Push-Location (Split-Path -Parent $PSScriptRoot)
try {
    $email = Read-Host 'Email of the NEW verified local admin applicant'
    if ($email -notmatch '^[a-zA-Z0-9._+-]+@[a-zA-Z0-9.-]+$') { throw 'Invalid email format.' }
    $sql = @'
BEGIN;
LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE;
UPDATE users SET role='admin',adminrequeststatus='approved'
WHERE lower(email)=lower(:'candidate') AND emailverified=1 AND totpsecret IS NOT NULL
AND logindatetime IS NOT NULL AND adminrequeststatus='pending' AND role='user'
AND NOT EXISTS (SELECT 1 FROM users WHERE role='admin')
RETURNING email,role;
COMMIT;
'@
    $sql | docker compose exec -T postgres-db psql -U postgres -d smart_assets -v ON_ERROR_STOP=1 -v "candidate=$email"
    if ($LASTEXITCODE -ne 0) { throw 'Database command failed.' }
    Write-Host 'UPDATE 1 means promoted. UPDATE 0 means no eligible account or an admin already exists.'
} finally { Pop-Location }
