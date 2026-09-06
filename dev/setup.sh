#!/usr/bin/env bash
#
# One-command local dev store for the Tradeaze Magento 2 module.
#
#   ./dev/setup.sh                     # boot the default lane
#   ./dev/setup.sh --magento 2.4.9     # boot the 2.4.9 lane
#
# Each Magento version is a "lane" defined by one file in dev/versions/,
# holding its PHP version, service images, ports and install directory. Lanes
# use separate compose projects and directories, so they can run side by side.
# Supporting a new Magento release means adding a file there.
#
# Installs Magento Open Source for the chosen lane (Mage-OS composer mirror,
# no auth keys) into a git-ignored directory under dev/, mounts this module
# into app/code, imports GB GeoNames data, enables the integration and seeds
# the Tradeaze fixtures. No sample data: the fixtures are the whole catalogue
# unless a lane sets DEPLOY_SAMPLE_DATA=1. See docs/development.md.

set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

MAGENTO_VERSION_ARG=""

while [ $# -gt 0 ]; do
    case "$1" in
        --magento)
            shift
            [ $# -gt 0 ] || { echo "ERROR: --magento needs a version, e.g. --magento 2.4.9" >&2; exit 1; }
            MAGENTO_VERSION_ARG="$1"
            ;;
        --magento=*) MAGENTO_VERSION_ARG="${1#--magento=}" ;;
        *) echo "ERROR: unknown argument '$1'" >&2; exit 1 ;;
    esac
    shift
done

# Resolve the lane. MAGENTO_VERSION from the environment overrides the
# default; --magento overrides both.
MAGENTO_VERSION="${MAGENTO_VERSION_ARG:-${MAGENTO_VERSION:-2.4.8}}"
VERSION_ENV="dev/versions/${MAGENTO_VERSION}.env"
if [ ! -f "$VERSION_ENV" ]; then
    echo "ERROR: no lane for Magento $MAGENTO_VERSION ($VERSION_ENV not found)." >&2
    echo "       Available lanes:" >&2
    ls -1 dev/versions/*.env 2>/dev/null | sed 's#dev/versions/#         #; s#\.env$##' >&2
    exit 1
fi

# Export the lane so docker compose, the Dockerfile build args and the
# in-container install script all agree on it.
set -a
# shellcheck disable=SC1090
. "$VERSION_ENV"
set +a

echo ">> Lane: Magento $MAGENTO_VERSION (PHP $PHP_VERSION, $DB_IMAGE, $SEARCH_IMAGE)"
echo ">> Install dir: dev/$MAGENTO_DIR_NAME   Storefront port: $HTTP_PORT"

if [ ! -f dev/.env ]; then
    cp dev/.env.example dev/.env
    echo ">> Created dev/.env from dev/.env.example (git-ignored)."
    echo ">> Add your Tradeaze staging API token to dev/.env, then re-run"
    echo ">> ./dev/setup.sh (or dev/scripts/configure-tradeaze.sh) to apply it."
fi

# Pre-create directories that must exist before the containers start:
# the web docroot, and the app/code mount target for this module. If
# Docker creates the mount path itself it does so as root, leaving app/
# unwritable for the in-container web user.
mkdir -p "dev/$MAGENTO_DIR_NAME/pub" \
         "dev/$MAGENTO_DIR_NAME/app/code/Tradeaze/ApiIntegration" \
         "dev/$MAGENTO_DIR_NAME/app/code/Tradeaze/DevFixtures"

if ! docker info >/dev/null 2>&1; then
    echo "ERROR: Docker daemon not reachable. Start Docker and re-run." >&2
    exit 1
fi

# Build the web image with www-data matching the host UID so the
# bind-mounted repo stays writable on both sides.
HOST_UID="$(id -u)"
export HOST_UID

dc=(docker compose -f dev/docker-compose.yml --env-file "$VERSION_ENV")

"${dc[@]}" up -d --build --wait

echo ">> Running Magento install inside the web container..."
"${dc[@]}" exec -T -u www-data web \
    bash /var/www/html/dev/scripts/install-magento.sh

echo ""
echo "=============================================================="
echo " Done (Magento $MAGENTO_VERSION)."
echo " Storefront:  http://localhost:$HTTP_PORT/"
echo " Admin:       http://localhost:$HTTP_PORT/admin  (admin / Admin123!)"
echo " Mock API:    http://localhost:$MOCK_PORT/__requests"
echo " Magento CLI: docker compose -f dev/docker-compose.yml \\"
echo "                --env-file $VERSION_ENV exec -u www-data web \\"
echo "                php /var/www/html/dev/$MAGENTO_DIR_NAME/bin/magento <cmd>"
echo "=============================================================="
