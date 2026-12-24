#!/usr/bin/env bash
set -Eeuo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT
mkdir -p "$TMP_DIR/bin"

cat > "$TMP_DIR/bin/curl" <<'CURL'
#!/usr/bin/env bash
set -Eeuo pipefail
output=""
url=""
while (($#)); do
  case "$1" in
    --output) output="$2"; shift 2 ;;
    --write-out|--connect-timeout|--max-time) shift 2 ;;
    --silent|--show-error) shift ;;
    *) url="$1"; shift ;;
  esac
done
[[ "${FAKE_CURL_ERROR:-0}" != "1" ]] || exit 7
path="${url#https://health.example}"
path="${path#http://127.0.0.1:8001}"
status=200
body="asset"
case "$path" in
  /up) body="ok" ;;
  /ready)
    if [[ "${FAKE_NOT_READY:-0}" == "1" ]]; then body='{"status":"not_ready"}'; else body='{"status":"ready"}'; fi
    ;;
  /vendor/pdfjs/VERSION) body="${FAKE_PDFJS_VERSION:-6.5.438}" ;;
  /vendor/pdfjs/NPM_INTEGRITY) body="sha512-vg8Pw1x+AFKy4AMDvhuWl5cOYV8d698UoEANoFFhc79hqXDnZQqnOXoxw3HG907WHOg1JYOvLhP756boddFxpA==" ;;
  /vendor/pdfjs/SHA256SUMS)
    hash="d59386e0ae435e292fbe0ebcdb954b75ed5fb3922091277cb19f798fc5d50718"
    body="$hash  ./legacy/build/pdf.mjs
$hash  ./legacy/build/pdf.worker.mjs
$hash  ./legacy/web/pdf_viewer.mjs
$hash  ./legacy/web/pdf_viewer.css
$hash  ./web/pdf_viewer.css
$hash  ./cmaps/Adobe-GB1-UCS2.bcmap
$hash  ./standard_fonts/LiberationSans-Regular.ttf"
    ;;
  /vendor/course-lab-runtime/VERSION) body="${FAKE_RUNTIME_VERSION:-sql.js=1.17.0
pyodide=314.0.8}" ;;
  /vendor/course-lab-runtime/NPM_INTEGRITY)
    body="sql.js@1.17.0 sha512-HNdo5+2eSTEm7iLcfXUd2mjZX3Oe+5mJ0uDgIpirS7gSLHhZIw9kWDWxNcDVeFGEIBxJlkgo525g0CZJoH8GgA==
pyodide@314.0.8 sha512-74Wq1kXOC+CCEzAfxuRAO701nAcCMLjf8NrwvWpu8S41dVMXwXmLQ05dYB+F4e46AdnGo0oq7YHSVUpHsoarLQ==" ;;
  /vendor/course-lab-runtime/SHA256SUMS)
    hash="d59386e0ae435e292fbe0ebcdb954b75ed5fb3922091277cb19f798fc5d50718"
    body="$hash  ./sqljs/sql-wasm.js
$hash  ./sqljs/sql-wasm.wasm
$hash  ./pyodide/pyodide.mjs
$hash  ./pyodide/pyodide.asm.mjs
$hash  ./pyodide/pyodide.asm.wasm
$hash  ./pyodide/python_stdlib.zip
$hash  ./pyodide/pyodide-lock.json
$hash  ./LICENSES/SQLJS-MIT.txt
$hash  ./LICENSES/PYODIDE-MPL-2.0.txt"
    ;;
esac
if [[ "${FAKE_FAIL_PATH:-}" == "$path" ]]; then status=404; body="missing"; fi
if [[ "${FAKE_CORRUPT_PATH:-}" == "$path" ]]; then body="corrupted asset"; fi
printf '%s' "$body" > "$output"
printf '%s' "$status"
CURL
chmod +x "$TMP_DIR/bin/curl"

run_health_check() {
  PATH="$TMP_DIR/bin:$PATH" FARAST_BASE_URL="https://health.example" "$@" bash "$ROOT_DIR/scripts/ops/health-check.sh"
}

run_health_check
echo "PASS: healthy application and complete PDF.js runtime"

PATH="$TMP_DIR/bin:$PATH" FARAST_BASE_URL="http://127.0.0.1:8001" bash "$ROOT_DIR/scripts/ops/health-check.sh"
echo "PASS: localhost HTTP is allowed for development only"

if FAKE_FAIL_PATH="/vendor/pdfjs/legacy/build/pdf.worker.mjs" run_health_check >/dev/null 2>&1; then
  echo "FAIL: missing PDF.js worker was accepted" >&2
  exit 1
fi
echo "PASS: missing worker is rejected"

if FAKE_PDFJS_VERSION="0.0.0" run_health_check >/dev/null 2>&1; then
  echo "FAIL: unexpected PDF.js version was accepted" >&2
  exit 1
fi
echo "PASS: wrong PDF.js version is rejected"

if FAKE_CORRUPT_PATH="/vendor/pdfjs/legacy/build/pdf.worker.mjs" run_health_check >/dev/null 2>&1; then
  echo "FAIL: corrupted PDF.js asset checksum was accepted" >&2
  exit 1
fi
echo "PASS: corrupted PDF.js asset checksum is rejected"

if FAKE_FAIL_PATH="/vendor/course-lab-runtime/pyodide/pyodide.asm.wasm" run_health_check >/dev/null 2>&1; then
  echo "FAIL: missing Pyodide runtime was accepted" >&2
  exit 1
fi
echo "PASS: missing Pyodide runtime is rejected"

if FAKE_RUNTIME_VERSION= run_health_check >/dev/null 2>&1; then
  echo "FAIL: database readiness failure was accepted" >&2
  exit 1
fi
echo "PASS: application readiness failure is rejected"

if FAKE_CURL_ERROR=1 run_health_check >/dev/null 2>&1; then
  echo "FAIL: network failure was accepted" >&2
  exit 1
fi
echo "PASS: network failure is rejected"
sql.js=0.0.0\npyodide=314.0.8' run_health_check >/dev/null 2>&1; then
  echo "FAIL: unexpected course-lab runtime version was accepted" >&2
  exit 1
fi
echo "PASS: wrong course-lab runtime version is rejected"

if FAKE_CORRUPT_PATH="/vendor/course-lab-runtime/pyodide/pyodide.asm.wasm" run_health_check >/dev/null 2>&1; then
  echo "FAIL: corrupted Pyodide runtime checksum was accepted" >&2
  exit 1
fi
echo "PASS: corrupted course-lab runtime checksum is rejected"

if FAKE_NOT_READY=1 run_health_check >/dev/null 2>&1; then
  echo "FAIL: database readiness failure was accepted" >&2
  exit 1
fi
echo "PASS: application readiness failure is rejected"

if FAKE_CURL_ERROR=1 run_health_check >/dev/null 2>&1; then
  echo "FAIL: network failure was accepted" >&2
  exit 1
fi
echo "PASS: network failure is rejected"
