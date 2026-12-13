#!/usr/bin/env bash
#
# Pick up module code changes in a running dev store.
#
#   ./dev/scripts/refresh.sh              # the default lane
#   LANE=2.4.9 ./dev/scripts/refresh.sh   # a specific lane
#   ./dev/scripts/refresh.sh --test       # refresh, then run the tests
#
# src/ is bind-mounted, so most edits are live with no action at all. Two kinds
# are not, and both fail confusingly:
#
#   * Changing a constructor leaves a stale generated interceptor built from
#     the old signature. Symptom: a TypeError, or a console command vanishing
#     from `bin/magento list`.
#   * Changing di.xml, config.xml, system.xml or layout XML is cached.
#     Symptom: the change silently does nothing.
#
# This clears both. It is the fast path — a full `setup:upgrade` is only
# needed when adding a module or a schema/data patch.

set -uo pipefail

DEV_DIR="$(cd "$(dirname "$0")/.." && pwd)"
LANE="${LANE:-2.4.8}"
VERSION_ENV="$DEV_DIR/versions/${LANE}.env"

fail() { echo "ERROR: $*" >&2; exit 1; }

[ -f "$VERSION_ENV" ] || fail "no lane file at $VERSION_ENV"
set -a
# shellcheck disable=SC1090
. "$VERSION_ENV"
set +a

RUN_TESTS=0
[ "${1:-}" = "--test" ] && RUN_TESTS=1

COMPOSE="docker compose -f $DEV_DIR/docker-compose.yml --env-file $VERSION_ENV"
MAGENTO_ROOT="/var/www/html/dev/${MAGENTO_DIR_NAME:-magento}"

echo ">> Refreshing Magento ${MAGENTO_VERSION:-?} (lane $LANE)"

$COMPOSE exec -T -u www-data -w "$MAGENTO_ROOT" web bash -c '
    rm -rf generated/code/Tradeaze generated/metadata
    bin/magento cache:flush >/dev/null 2>&1
' || fail "could not refresh the store — is the $LANE lane running?"

echo ">> Generated code cleared and caches flushed."

if [ "$RUN_TESTS" -eq 1 ]; then
    echo
    LANE="$LANE" "$DEV_DIR/scripts/smoke-test.sh" "http://localhost:${HTTP_PORT:-8080}" || exit 1
    echo
    LANE="$LANE" "$DEV_DIR/scripts/acceptance-test.sh" || exit 1
fi
