#!/usr/bin/env bash
# Lint all PHP/JS sources and run the focused WordPress Coding Standards checks.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

status=0

while IFS= read -r -d '' file; do
    if ! php -l "$file" >/dev/null; then
        php -l "$file" || true
        status=1
    fi
done < <(find omniseller-hub tests -name '*.php' -not -path '*/vendor/*' -print0)

if ! command -v node >/dev/null 2>&1; then
    echo "node is required for JavaScript syntax checks." >&2
    exit 1
fi

while IFS= read -r -d '' file; do
    if ! node --check "$file"; then
        echo "JavaScript syntax check failed: $file" >&2
        status=1
    fi
done < <(find omniseller-hub/assets omniseller-hub/tests/browser -type f \( -name '*.js' -o -name '*.mjs' \) -print0)

if [ ! -x "$ROOT/vendor/bin/phpcs" ]; then
    echo "Run 'composer install' before linting (vendor/bin/phpcs is missing)." >&2
    exit 1
fi

php -d memory_limit=1G "$ROOT/vendor/bin/phpcs" --standard="$ROOT/phpcs.xml.dist"

if [ "$status" -ne 0 ]; then
    exit 1
fi

echo "Lint and focused PHPCS checks passed."
