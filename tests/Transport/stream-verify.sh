#!/usr/bin/env bash
set -euo pipefail

BASE_URL="${1:-http://127.0.0.1:8000}"

echo "=== 1. Health live (HTTP/1.1) ==="
curl --http1.1 -sS -o /dev/null -w "http_code=%{http_code} http_version=%{http_version} ttfb=%{time_starttransfer}s\n" "${BASE_URL}/_health/live"

echo "=== 2. Health live (HTTP/2 prior knowledge or fallback) ==="
curl --http2 -sS -o /dev/null -w "http_code=%{http_code} http_version=%{http_version} ttfb=%{time_starttransfer}s\n" "${BASE_URL}/_health/live"

echo "=== 3. Early-Data 0-RTT mutation rejection (expect 425) ==="
curl --http1.1 -sS -X POST -H "Early-Data: 1" -o /dev/null -w "http_code=%{http_code}\n" "${BASE_URL}/_internal/test/delivery/early-data-post" || true

echo "=== 4. Optional HTTP/3 check (edge only) ==="
if curl --help all 2>/dev/null | grep -q -- "--http3-only" && [[ "${BASE_URL}" == https://* ]]; then
    curl --http3-only -sS -o /dev/null -w "http_code=%{http_code} http_version=%{http_version}\n" "${BASE_URL}/_health/live"
else
    echo "SKIPPED: HTTP/3 requires HTTPS edge + curl with --http3-only (local origin runs HTTP/1.1 & HTTP/2)."
fi
