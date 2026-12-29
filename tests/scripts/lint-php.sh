#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
START_TS="$(date +%s)"
JOBS="${PHP_LINT_JOBS:-8}"

FILES=()
while IFS= read -r -d '' file; do
  FILES+=("$file")
done < <(find "$ROOT_DIR" \
  \( -path "$ROOT_DIR/vendor" -o -path "$ROOT_DIR/.git" -o -path "$ROOT_DIR/node_modules" \) -prune -o \
  -type f -name '*.php' -print0 | sort -z)

COUNT="${#FILES[@]}"
PHP_VER="$(php -r 'echo PHP_VERSION;')"
PHP_MAJOR_MINOR="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"

FAILED=0
if php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);'; then
  # PHP 8.3+ supports linting multiple files in a single process.
  if ! php -l "${FILES[@]}" >/dev/null; then
    FAILED=1
  fi
else
  if ! printf '%s\0' "${FILES[@]}" | xargs -0 -P "$JOBS" -n 1 php -l >/dev/null; then
    FAILED=1
  fi
fi

ELAPSED="$(( $(date +%s) - START_TS ))"
echo "L1 PHP lint: PHP=${PHP_VER} (${PHP_MAJOR_MINOR}) checked=${COUNT} failed=${FAILED} duration=${ELAPSED}s"

if [ "$FAILED" -ne 0 ]; then
  exit 1
fi
