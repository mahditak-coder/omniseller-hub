#!/usr/bin/env bash
#
# Runs the integration suites against a disposable WordPress installation.
#
#   OSH_TEST_WP_PATH=/path/to/wordpress \
#   OSH_TEST_ALLOW_WRITE=1 \
#   bash tests/run-integration.sh
#
# The target database name must contain test, qa, sandbox or ci.
# Optional: OSH_TEST_SUITE="activation upgrade orders" to run a subset.
# For a legacy (HPOS disabled) run set OSH_EXPECT_LEGACY_ORDERS=1 after disabling HPOS.
set -u

DIR=$(cd "$(dirname "$0")" && pwd)
WP_PATH=${OSH_TEST_WP_PATH:-}
WP_BIN=$(command -v "${OSH_TEST_WP:-wp}" 2>/dev/null || true)

if [ -z "$WP_PATH" ] || [ ! -f "$WP_PATH/wp-load.php" ]; then
    echo "OSH_TEST_WP_PATH must point to a WordPress installation (wp-load.php)." >&2
    exit 2
fi
if [ -z "$WP_BIN" ]; then
    echo "WP-CLI was not found. Set OSH_TEST_WP to its path." >&2
    exit 2
fi
if [ "${OSH_TEST_ALLOW_WRITE:-}" != "1" ]; then
    echo "Set OSH_TEST_ALLOW_WRITE=1 only for a disposable database." >&2
    exit 3
fi

wp_run() {
    php -d memory_limit=512M "$WP_BIN" "$@" --path="$WP_PATH" --allow-root
}

export OSH_TEST_WP_BIN="$WP_BIN"
export OSH_TEST_WP_PATH="$WP_PATH"

if ! wp_run plugin is-active omniseller-hub >/dev/null 2>&1; then
    echo "OmniSeller Hub is not active in $WP_PATH." >&2
    exit 4
fi

echo "PHP: $(php -r 'echo PHP_VERSION;')"
echo "WordPress: $(wp_run core version 2>/dev/null)"
echo "WooCommerce: $(wp_run plugin get woocommerce --field=version 2>/dev/null || echo 'not installed')"

SUITES=${OSH_TEST_SUITE:-"activation upgrade phase1 phase2 phase3 phase4 phase5 phase6 phase7a phase7b phase4-scale remediation remediation-automation automation-concurrency remediation-ownership remediation-misc remediation-queries bale templates media tracking completion reservations inventory-retirement queue queue-concurrency publishing-concurrency delete-message orders security audit uninstall"}
failures=0
for suite in $SUITES; do
    echo
    echo "===== integration: $suite ====="
    if ! wp_run eval-file "$DIR/integration/test-$suite.php"; then
        failures=$((failures + 1))
    fi
done

echo
echo "integration suites failed: $failures"
[ "$failures" -eq 0 ] && exit 0 || exit 1
