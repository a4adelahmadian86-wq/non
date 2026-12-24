#!/usr/bin/env bash
set -euo pipefail

SQLJS_VERSION="1.17.0"
PYODIDE_VERSION="314.0.8"
SQLJS_INTEGRITY="sha512-HNdo5+2eSTEm7iLcfXUd2mjZX3Oe+5mJ0uDgIpirS7gSLHhZIw9kWDWxNcDVeFGEIBxJlkgo525g0CZJoH8GgA=="
PYODIDE_INTEGRITY="sha512-74Wq1kXOC+CCEzAfxuRAO701nAcCMLjf8NrwvWpu8S41dVMXwXmLQ05dYB+F4e46AdnGo0oq7YHSVUpHsoarLQ=="

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP_DIR="$(mktemp -d)"
TARGET_DIR="$ROOT_DIR/public/vendor/course-lab-runtime"
TARGET_PARENT="$(dirname "$TARGET_DIR")"
STAGING_DIR=""
cleanup() {
  rm -rf "$TMP_DIR"
  if [ -n "${STAGING_DIR:-}" ] && [ -d "$STAGING_DIR" ]; then rm -rf "$STAGING_DIR"; fi
}
trap cleanup EXIT
mkdir -p "$TARGET_PARENT"

SQL_PACK_JSON="$(npm pack --ignore-scripts --json --pack-destination "$TMP_DIR" "sql.js@${SQLJS_VERSION}")"
PYODIDE_PACK_JSON="$(npm pack --ignore-scripts --json --pack-destination "$TMP_DIR" "pyodide@${PYODIDE_VERSION}")"
package_integrity() {
  node -e 'const result=JSON.parse(process.argv[1]); const value=result[0]?.integrity; if (!value) process.exit(1); process.stdout.write(value);' "$1"
}
SQL_RECEIVED_INTEGRITY="$(package_integrity "$SQL_PACK_JSON")"
PYODIDE_RECEIVED_INTEGRITY="$(package_integrity "$PYODIDE_PACK_JSON")"

if [ "$SQL_RECEIVED_INTEGRITY" != "$SQLJS_INTEGRITY" ]; then
  echo "sql.js package integrity mismatch for $SQLJS_VERSION" >&2
  echo "Expected: $SQLJS_INTEGRITY" >&2
  echo "Received: $SQL_RECEIVED_INTEGRITY" >&2
  exit 1
fi
if [ "$PYODIDE_RECEIVED_INTEGRITY" != "$PYODIDE_INTEGRITY" ]; then
  echo "Pyodide package integrity mismatch for $PYODIDE_VERSION" >&2
  echo "Expected: $PYODIDE_INTEGRITY" >&2
  echo "Received: $PYODIDE_RECEIVED_INTEGRITY" >&2
  exit 1
fi

mkdir -p "$TMP_DIR/sqljs" "$TMP_DIR/pyodide"
tar -xzf "$TMP_DIR/sql.js-${SQLJS_VERSION}.tgz" -C "$TMP_DIR/sqljs"
tar -xzf "$TMP_DIR/pyodide-${PYODIDE_VERSION}.tgz" -C "$TMP_DIR/pyodide"
SQL_PACKAGE_DIR="$TMP_DIR/sqljs/package"
PYODIDE_PACKAGE_DIR="$TMP_DIR/pyodide/package"

SQL_PACKAGE_VERSION="$(node -p "require('$SQL_PACKAGE_DIR/package.json').version")"
PYODIDE_PACKAGE_VERSION="$(node -p "require('$PYODIDE_PACKAGE_DIR/package.json').version")"
if [ "$SQL_PACKAGE_VERSION" != "$SQLJS_VERSION" ] || [ "$PYODIDE_PACKAGE_VERSION" != "$PYODIDE_VERSION" ]; then
  echo "Unexpected browser runtime package version." >&2
  exit 1
fi

for required in \
  "$SQL_PACKAGE_DIR/dist/sql-wasm.js" \
  "$SQL_PACKAGE_DIR/dist/sql-wasm.wasm" \
  "$PYODIDE_PACKAGE_DIR/pyodide.mjs" \
  "$PYODIDE_PACKAGE_DIR/pyodide.asm.mjs" \
  "$PYODIDE_PACKAGE_DIR/pyodide.asm.wasm" \
  "$PYODIDE_PACKAGE_DIR/python_stdlib.zip" \
  "$PYODIDE_PACKAGE_DIR/pyodide-lock.json" \
  "$ROOT_DIR/licenses/SQLJS-MIT.txt" \
  "$ROOT_DIR/licenses/PYODIDE-MPL-2.0.txt"; do
  if [ ! -s "$required" ]; then
    echo "Pinned browser runtime package is missing required asset: $required" >&2
    exit 1
  fi
done

STAGING_DIR="$(mktemp -d "$TARGET_PARENT/.course-lab-runtime.XXXXXX")"
mkdir -p "$STAGING_DIR/sqljs" "$STAGING_DIR/pyodide" "$STAGING_DIR/LICENSES"
cp "$SQL_PACKAGE_DIR/dist/sql-wasm.js" "$STAGING_DIR/sqljs/sql-wasm.js"
cp "$SQL_PACKAGE_DIR/dist/sql-wasm.wasm" "$STAGING_DIR/sqljs/sql-wasm.wasm"
cp "$PYODIDE_PACKAGE_DIR/pyodide.mjs" "$STAGING_DIR/pyodide/pyodide.mjs"
cp "$PYODIDE_PACKAGE_DIR/pyodide.asm.mjs" "$STAGING_DIR/pyodide/pyodide.asm.mjs"
cp "$PYODIDE_PACKAGE_DIR/pyodide.asm.wasm" "$STAGING_DIR/pyodide/pyodide.asm.wasm"
cp "$PYODIDE_PACKAGE_DIR/python_stdlib.zip" "$STAGING_DIR/pyodide/python_stdlib.zip"
cp "$PYODIDE_PACKAGE_DIR/pyodide-lock.json" "$STAGING_DIR/pyodide/pyodide-lock.json"
cp "$ROOT_DIR/licenses/SQLJS-MIT.txt" "$STAGING_DIR/LICENSES/SQLJS-MIT.txt"
cp "$ROOT_DIR/licenses/PYODIDE-MPL-2.0.txt" "$STAGING_DIR/LICENSES/PYODIDE-MPL-2.0.txt"

printf 'sql.js=%s\npyodide=%s\n' "$SQLJS_VERSION" "$PYODIDE_VERSION" > "$STAGING_DIR/VERSION"
printf 'sql.js@%s %s\npyodide@%s %s\n' "$SQLJS_VERSION" "$SQL_RECEIVED_INTEGRITY" "$PYODIDE_VERSION" "$PYODIDE_RECEIVED_INTEGRITY" > "$STAGING_DIR/NPM_INTEGRITY"
(
  cd "$STAGING_DIR"
  find . -type f ! -name SHA256SUMS -print0 | sort -z | xargs -0 sha256sum > SHA256SUMS
  sha256sum -c SHA256SUMS >/dev/null
)

for required in \
  "$STAGING_DIR/sqljs/sql-wasm.js" \
  "$STAGING_DIR/sqljs/sql-wasm.wasm" \
  "$STAGING_DIR/pyodide/pyodide.mjs" \
  "$STAGING_DIR/pyodide/pyodide.asm.mjs" \
  "$STAGING_DIR/pyodide/pyodide.asm.wasm" \
  "$STAGING_DIR/pyodide/python_stdlib.zip" \
  "$STAGING_DIR/pyodide/pyodide-lock.json" \
  "$STAGING_DIR/LICENSES/SQLJS-MIT.txt" \
  "$STAGING_DIR/LICENSES/PYODIDE-MPL-2.0.txt" \
  "$STAGING_DIR/SHA256SUMS"; do
  if [ ! -s "$required" ]; then
    echo "Staged browser runtime payload is incomplete: $required" >&2
    exit 1
  fi
done

BACKUP_DIR="$(mktemp -d "$TARGET_PARENT/.course-lab-runtime-backup.XXXXXX")"\nrmdir "$BACKUP_DIR"
rm -rf "$BACKUP_DIR"
if [ -d "$TARGET_DIR" ]; then mv "$TARGET_DIR" "$BACKUP_DIR"; fi
if ! mv "$STAGING_DIR" "$TARGET_DIR"; then
  rm -rf "$TARGET_DIR"
  if [ -d "$BACKUP_DIR" ]; then mv "$BACKUP_DIR" "$TARGET_DIR"; fi
  echo "Could not activate the verified browser runtime payload." >&2
  exit 1
fi
STAGING_DIR=""
rm -rf "$BACKUP_DIR"

echo "Prepared verified, self-hosted sql.js $SQLJS_VERSION and Pyodide $PYODIDE_VERSION in public/vendor/course-lab-runtime"
