#!/usr/bin/env bash
#
# Installs and configures the dev store inside the web container. Invoked by
# dev/setup.sh, but safe to re-run directly at any time: every step is
# idempotent. The Magento version, install directory and service versions all
# come from the active lane (dev/versions/<version>.env).

set -euo pipefail

REPO_ROOT="${REPO_ROOT:-/var/www/html}"
MAGENTO_DIR="$REPO_ROOT/dev/${MAGENTO_DIR_NAME:-magento}"
MAGENTO_VERSION="${MAGENTO_VERSION:-2.4.8-p5}"
# mirror.mage-os.org serves verbatim magento/* Open Source packages
# without auth keys (repo.mage-os.org is the separate Mage-OS
# distribution and does not provide magento/project-community-edition).
MAGE_OS_REPO="${MAGE_OS_REPO:-https://mirror.mage-os.org}"

# Load git-ignored local settings (Tradeaze API token etc.).
if [ -f "$REPO_ROOT/dev/.env" ]; then
    set -a
    # shellcheck disable=SC1091
    . "$REPO_ROOT/dev/.env"
    set +a
fi

# Service defaults match dev/docker-compose.yml.
DB_HOST="${DB_HOST:-db}"
DB_NAME="${DB_NAME:-db}"
DB_USER="${DB_USER:-db}"
DB_PASSWORD="${DB_PASSWORD:-db}"
OPENSEARCH_HOST="${OPENSEARCH_HOST:-opensearch}"
OPENSEARCH_PORT="${OPENSEARCH_PORT:-9200}"
BASE_URL="${BASE_URL:-http://localhost:${HTTP_PORT:-8080}}"
BASE_URL="${BASE_URL%/}/"
ADMIN_USER="${ADMIN_USER:-admin}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-Admin123!}"
ADMIN_EMAIL="${ADMIN_EMAIL:-admin@example.com}"

echo ">> Magento root: $MAGENTO_DIR (version $MAGENTO_VERSION, base URL $BASE_URL)"

# --- 1. Create the Magento project skeleton (Mage-OS mirror, no auth keys) ---
# If a skeleton exists but was created for a different Magento version — the
# lane was re-pointed, or a previous attempt failed part-way — reusing it
# produces a confusing resolution error against the old version. Say so
# plainly instead.
if [ -f "$MAGENTO_DIR/composer.json" ]; then
    EXISTING_VERSION="$(php -r '
        $c = json_decode(file_get_contents($argv[1]), true);
        echo $c["require"]["magento/product-community-edition"] ?? "";
    ' "$MAGENTO_DIR/composer.json")"
    if [ -n "$EXISTING_VERSION" ] && [ "$EXISTING_VERSION" != "$MAGENTO_VERSION" ]; then
        echo "ERROR: $MAGENTO_DIR was created for Magento $EXISTING_VERSION," >&2
        echo "       but this lane asks for $MAGENTO_VERSION." >&2
        echo "       Remove it and re-run:  rm -rf $MAGENTO_DIR" >&2
        exit 1
    fi
fi

if [ ! -f "$MAGENTO_DIR/composer.json" ]; then
    echo ">> Creating Magento project skeleton from $MAGE_OS_REPO ..."
    # create-project needs an empty target; pub/ may already exist
    # (web server docroot), so build the skeleton in a temp dir and copy over.
    SKELETON="$(mktemp -d)"
    rmdir "$SKELETON"
    composer create-project --repository-url="$MAGE_OS_REPO" --no-install \
        "magento/project-community-edition:$MAGENTO_VERSION" "$SKELETON"
    mkdir -p "$MAGENTO_DIR"
    cp -a "$SKELETON/." "$MAGENTO_DIR/"
    rm -rf "$SKELETON"
fi

cd "$MAGENTO_DIR"

# --- 2. Point composer at the Mage-OS mirror --------------------------------
echo ">> Configuring composer repositories (Mage-OS mirror) ..."
php -r '
    $file = "composer.json";
    $json = json_decode(file_get_contents($file), true);
    $json["repositories"] = [
        "mage-os-mirror" => ["type" => "composer", "url" => getenv("MAGE_OS_REPO") ?: "https://mirror.mage-os.org"],
    ];

    // Magento ships composer-dependency-version-audit-plugin, a guard against
    // dependency-confusion attacks: it refuses to install when a package has a
    // higher matching version on packagist than in a "private" repository,
    // which is how it sees the Mage-OS mirror.
    //
    // magento/magento-composer-installer is required as ">=0.4.0". The mirror
    // tops out at 0.4.0 while packagist has 0.5.0, so the guard fires. On
    // 2.4.8 the skeleton ships a composer.lock and nothing is solved, so it
    // never runs; the 2.4.9 skeleton has no lock, so it does.
    //
    // Pinning the root requirement does not help: the plugin inspects every
    // candidate version in the pool, and the transitive ">=0.4.0" from
    // product-community-edition still admits 0.5.0 from packagist.
    //
    // Disabling packagist does not help either: the mirror only carries
    // magento/* packages, so guzzle, symfony and laminas would stop resolving.
    //
    // So the plugin is replaced, which stops composer installing it at all.
    // This is a dev-store-only decision: the guard protects merchants who
    // combine repo.magento.com with packagist, whereas this store points at a
    // known community mirror on purpose. Never do this on a merchant install.
    $json["replace"]["magento/composer-dependency-version-audit-plugin"] = "*";

    file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
'

rm -rf vendor/magento/composer-dependency-version-audit-plugin

if [ ! -f vendor/autoload.php ]; then
    echo ">> Installing Magento dependencies (this takes a while) ..."
    composer install --no-interaction --no-progress
fi

# --- 3. The Tradeaze module ---------------------------------------------------
# The repo's src/ is bind-mounted at app/code/Tradeaze/ApiIntegration (see
# dev/docker-compose.yml), so Magento picks the module up and edits are live.
if [ ! -f app/code/Tradeaze/ApiIntegration/registration.php ]; then
    echo "ERROR: app/code/Tradeaze/ApiIntegration is not mounted in $MAGENTO_DIR." >&2
    echo "       Check the web container's volumes and restart the stack." >&2
    exit 1
fi

# --- 4. Install Magento -----------------------------------------------------
# Magento writes app/etc/env.php early and only adds the "install" key once
# the install has actually succeeded. Testing for the file alone means a
# failed install is mistaken for a finished one on the next run, leaving a
# store with configuration but no schema.
magento_is_installed() {
    [ -f app/etc/env.php ] || return 1
    php -r '$c = include "app/etc/env.php"; exit(isset($c["install"]["date"]) ? 0 : 1);'
}

if ! magento_is_installed; then
    echo ">> Running setup:install ..."
    bin/magento setup:install \
        --base-url="$BASE_URL" \
        --db-host="$DB_HOST" \
        --db-name="$DB_NAME" \
        --db-user="$DB_USER" \
        --db-password="$DB_PASSWORD" \
        --search-engine=opensearch \
        --opensearch-host="$OPENSEARCH_HOST" \
        --opensearch-port="$OPENSEARCH_PORT" \
        --opensearch-index-prefix=magento2 \
        --admin-firstname=Admin \
        --admin-lastname=Local \
        --admin-email="$ADMIN_EMAIL" \
        --admin-user="$ADMIN_USER" \
        --admin-password="$ADMIN_PASSWORD" \
        --language=en_GB \
        --currency=GBP \
        --timezone=Europe/London \
        --use-rewrites=1 \
        --backend-frontname=admin
fi

# --- 5. Luma sample data (optional; off by default) -------------------------
# The dev store is lean unless asked otherwise: the Tradeaze fixtures include
# their own ineligible product, so no test needs Luma, and skipping it saves a
# second composer run plus a full-catalogue reindex.
if [ "${DEPLOY_SAMPLE_DATA:-0}" = "1" ]; then
    if ! grep -q '"magento/module-catalog-sample-data"' composer.json; then
        echo ">> Deploying Luma sample data (via Mage-OS mirror) ..."
        bin/magento sampledata:deploy
    fi
else
    echo ">> Skipping Luma sample data (DEPLOY_SAMPLE_DATA=0)."
fi

# setup:install enables every module present at install time; this covers a
# store installed before the module was mounted.
bin/magento module:enable Tradeaze_ApiIntegration || true
# Dev-only fixtures module (mounted into app/code by the dev compose file
# only). Provides bin/magento tradeaze:dev:seed.
bin/magento module:enable Tradeaze_DevFixtures || true

echo ">> Running setup:upgrade ..."
bin/magento setup:upgrade

# --- 6. Dev-mode defaults ---------------------------------------------------
if ! bin/magento deploy:mode:show | grep -q developer; then
    echo ">> Switching to developer mode ..."
    bin/magento deploy:mode:set developer
fi
# 2FA gets in the way of local admin logins.
bin/magento module:disable Magento_AdminAdobeImsTwoFactorAuth || true
bin/magento module:disable Magento_TwoFactorAuth || true
# Stable admin URLs (no per-session secret key) so the admin is easy to
# script against locally and in the smoke test. Dev store only — never
# do this in production.
bin/magento config:set admin/security/use_form_key 0

# --- 7. GB GeoNames data ----------------------------------------------------
# The module's ValidateGeoNames backend model refuses to enable the
# integration until GB GeoNames data has been imported.
echo ">> Importing GB GeoNames data ..."
bin/magento inventory-geonames:import GB

# --- 8. Configure the Tradeaze integration ----------------------------------
"$REPO_ROOT/dev/scripts/configure-tradeaze.sh"

# --- 9. Seed the Tradeaze fixtures ------------------------------------------
# Without these the store has no Tradeaze-enabled product and no GB pickup
# source, so the carrier can never return a rate. Idempotent: a re-run plans
# no writes. --verify asserts the state without writing.
echo ">> Seeding Tradeaze dev fixtures ..."
bin/magento tradeaze:dev:seed

# --- 10. Finish up ----------------------------------------------------------
echo ">> Reindexing and flushing caches ..."
bin/magento indexer:reindex
bin/magento cache:flush

echo ">> Magento install complete."
