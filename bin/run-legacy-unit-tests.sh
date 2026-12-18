#!/usr/bin/env bash
# Runs the dependency-free legacy PHP unit checks and aggregates failures.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

failures=0
count=0

for file in omniseller-hub/tests/test-*.php; do
    [ -e "$file" ] || continue
    count=$((count + 1))
    echo "===== $file ====="
    if ! php -d memory_limit=512M "$file"; then
        failures=$((failures + 1))
    fi
done

if [ "$count" -eq 0 ]; then
    echo "No legacy unit test files were found." >&2
    exit 1
fi

echo "Legacy unit test files: $count, failed: $failures"
[ "$failures" -eq 0 ]
