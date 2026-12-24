#!/usr/bin/env bash
set -Eeuo pipefail

: "${FARAST_BASE_URL:?Set FARAST_BASE_URL to the HTTPS base URL of the deployed application}"

case "$FARAST_BASE_URL" in
  https://*) ;;
  http://localhost|http://localhost:*|http://127.0.0.1|http://127.0.0.1:*|http://\[::1\]|http://\[::1\]:*) ;;
  *)
    echo "FARAST_BASE_URL must use HTTPS, except for localhost/127.0.0.1/::1 development URLs." >&2
    exit 2
    ;;
esac

base_url="${FARAST_BASE_URL%/}"
response_file="$(mktemp)"
trap 'rm -f "$response_file"' EXIT

check_status() {
  local path="$1"
  local status

  if ! status="$(curl --silent --show-error \
    --connect-timeout "${FARAST_HEALTH_CONNECT_TIMEOUT:-5}" \
    --max-time "${FARAST_HEALTH_TIMEOUT:-15}" \
    --output "$response_file" \
    --write-out '%{http_code}' \
    "$base_url$path")"; then
    echo "Health request failed: $path" >&2
    exit 1
  fi

  if [[ "$status" != "200" ]]; then
    echo "Health request returned HTTP $status: $path" >&2
    exit 1
  fi
}

check_public_asset() {
  local path="$1"
  check_status "$path"
  if [[ ! -s "$response_file" ]]; then
    echo "Required public asset is empty: $path" >&2
    exit 1
  fi
}

check_status "/up"
echo "Liveness: OK"

check_status "/ready"
if ! grep -Eq '"status"[[:space:]]*:[[:space:]]*"ready"' "$response_file"; then
  echo "Readiness endpoint returned HTTP 200 without the expected ready state." >&2
  exit 1
fi

echo "Readiness: OK"

# A database-only readiness check can pass while the PDF reader is unusable.
# Verify the exact pinned runtime deployed on the same origin as the application.
check_public_asset "/vendor/pdfjs/VERSION"
if ! grep -Fxq "6.5.438" "$response_file"; then
  echo "Unexpected or missing PDF.js runtime version; expected 6.5.438." >&2
  exit 1
fi

check_public_asset "/vendor/pdfjs/NPM_INTEGRITY"
if ! grep -Fxq "sha512-vg8Pw1x+AFKy4AMDvhuWl5cOYV8d698UoEANoFFhc79hqXDnZQqnOXoxw3HG907WHOg1JYOvLhP756boddFxpA==" "$response_file"; then
  echo "Unexpected or missing PDF.js npm integrity manifest." >&2
  exit 1
fi

check_public_asset "/vendor/pdfjs/SHA256SUMS"

required_assets=( \
  "legacy/build/pdf.mjs" \
  "legacy/build/pdf.worker.mjs" \
  "legacy/web/pdf_viewer.mjs" \
  "legacy/web/pdf_viewer.css" \
  "web/pdf_viewer.css" \
  "cmaps/Adobe-GB1-UCS2.bcmap" \
  "standard_fonts/LiberationSans-Regular.ttf" \
)

# Verify the published runtime files against the deployed SHA256 manifest.
# HTTP 200 and non-empty content alone cannot detect a stale or corrupted asset.
manifest_file="$(mktemp)"
trap 'rm -f "$response_file" "$manifest_file"' EXIT
check_public_asset "/vendor/pdfjs/SHA256SUMS"
cp "$response_file" "$manifest_file"

for asset in "${required_assets[@]}"; do
  check_public_asset "/vendor/pdfjs/$asset"
  actual_hash="$(sha256sum "$response_file" | awk '{print $1}')"
  expected_hash="$(awk -v path="./$asset" '$2 == path {print $1}' "$manifest_file")"
  if [[ -z "$expected_hash" || "$actual_hash" != "$expected_hash" ]]; then
    echo "PDF.js runtime asset checksum mismatch: $asset" >&2
    exit 1
  fi
done

echo "PDF.js runtime assets: OK (6.5.438, SHA-256 verified)"

# Verify both self-hosted execution runtimes. These are served only from this
# origin; no third-party CDN is required when a learner runs Python or SQL.
check_public_asset "/vendor/course-lab-runtime/VERSION"
if ! grep -Fxq "sql.js=1.17.0" "$response_file" || ! grep -Fxq "pyodide=314.0.8" "$response_file"; then
  echo "Unexpected or missing course-lab runtime versions." >&2
  exit 1
fi

check_public_asset "/vendor/course-lab-runtime/NPM_INTEGRITY"
if ! grep -Fxq "sql.js@1.17.0 sha512-HNdo5+2eSTEm7iLcfXUd2mjZX3Oe+5mJ0uDgIpirS7gSLHhZIw9kWDWxNcDVeFGEIBxJlkgo525g0CZJoH8GgA==" "$response_file" \
  || ! grep -Fxq "pyodide@314.0.8 sha512-74Wq1kXOC+CCEzAfxuRAO701nAcCMLjf8NrwvWpu8S41dVMXwXmLQ05dYB+F4e46AdnGo0oq7YHSVUpHsoarLQ==" "$response_file"; then
  echo "Unexpected or missing course-lab runtime npm integrity manifest." >&2
  exit 1
fi

check_public_asset "/vendor/course-lab-runtime/SHA256SUMS"
cp "$response_file" "$manifest_file"
required_runtime_assets=( \
  "sqljs/sql-wasm.js" \
  "sqljs/sql-wasm.wasm" \
  "pyodide/pyodide.mjs" \
  "pyodide/pyodide.asm.mjs" \
  "pyodide/pyodide.asm.wasm" \
  "pyodide/python_stdlib.zip" \
  "pyodide/pyodide-lock.json" \
  "LICENSES/SQLJS-MIT.txt" \
  "LICENSES/PYODIDE-MPL-2.0.txt" \
)
for asset in "${required_runtime_assets[@]}"; do
  check_public_asset "/vendor/course-lab-runtime/$asset"
  actual_hash="$(sha256sum "$response_file" | awk '{print $1}')"
  expected_hash="$(awk -v path="./$asset" '$2 == path {print $1}' "$manifest_file")"
  if [[ -z "$expected_hash" || "$actual_hash" != "$expected_hash" ]]; then
    echo "Course-lab runtime asset checksum mismatch: $asset" >&2
    exit 1
  fi
done

echo "Course-lab runtimes: OK (sql.js 1.17.0, Pyodide 314.0.8; SHA-256 verified)"
echo "FARAST post-deploy health checks passed."
