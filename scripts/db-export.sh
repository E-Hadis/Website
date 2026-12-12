#!/usr/bin/env bash
set -euo pipefail

OUTPUT="${1:-storage/app/exports/ehadis-latest.sql.gz}"
mkdir -p "$(dirname "$OUTPUT")"

echo "Exporting PostgreSQL 16 database from postgres container to ${OUTPUT} ..."
docker compose exec -T postgres sh -c 'pg_dump --clean --if-exists --no-owner --no-privileges -U "$POSTGRES_USER" -d "$POSTGRES_DB" | gzip -c' > "$OUTPUT"

sha256sum "$OUTPUT" > "${OUTPUT}.sha256"
echo "Done: ${OUTPUT} ($(cat "${OUTPUT}.sha256"))"
