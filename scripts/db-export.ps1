param(
    [string]$Output = "storage/app/exports/ehadis-latest.sql.gz"
)

$ErrorActionPreference = "Stop"
$dir = Split-Path -Parent $Output
if (-not (Test-Path $dir)) {
    New-Item -ItemType Directory -Path $dir -Force | Out-Null
}

Write-Host "Exporting PostgreSQL 16 database from postgres container to $Output ..."
docker compose exec -T postgres sh -c 'pg_dump --clean --if-exists --no-owner --no-privileges -U "$POSTGRES_USER" -d "$POSTGRES_DB" | gzip -c' > $Output

$hash = (Get-FileHash -Path $Output -Algorithm SHA256).Hash.ToLowerInvariant()
"$hash  $(Split-Path -Leaf $Output)" | Set-Content -Path "$Output.sha256" -NoNewline
Write-Host "Done: $Output (SHA-256: $hash)"
