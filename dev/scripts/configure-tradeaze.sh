#!/usr/bin/env bash
#
# Applies Tradeaze module configuration to the local dev store from
# dev/.env (git-ignored). Safe to re-run after editing dev/.env:
#
#   docker compose -f dev/docker-compose.yml --env-file dev/versions/2.4.8.env \
#       exec -T -u www-data web bash /var/www/html/dev/scripts/configure-tradeaze.sh

set -euo pipefail

REPO_ROOT="${REPO_ROOT:-/var/www/html}"
# Lane-aware: each Magento version installs under its own directory.
MAGENTO_DIR="$REPO_ROOT/dev/${MAGENTO_DIR_NAME:-magento}"

if [ -f "$REPO_ROOT/dev/.env" ]; then
    set -a
    # shellcheck disable=SC1091
    . "$REPO_ROOT/dev/.env"
    set +a
fi

cd "$MAGENTO_DIR"

echo ">> Configuring Tradeaze module ..."

# GB-first store. The Tradeaze carrier only serves GB (sallowspecific below),
# so a store defaulting to the US just adds friction to every test: the
# country select starts on the wrong value and address validation expects a
# state. Locale and currency are already en_GB/GBP from setup:install.
bin/magento config:set general/country/default GB
bin/magento config:set general/country/allow GB
bin/magento config:set general/locale/weight_unit kgs

# Shipping origin matches the seeded pickup source, so admin order creation
# and any tax/origin logic agree with what the carrier sends to Tradeaze.
bin/magento config:set shipping/origin/country_id GB
bin/magento config:set shipping/origin/postcode "E1 6AN"
bin/magento config:set shipping/origin/city London
bin/magento config:set shipping/origin/street_line1 "1 Commercial Street"

# Shipping carrier
bin/magento config:set carriers/tradeaze/active 1
bin/magento config:set carriers/tradeaze/title "Tradeaze Delivery"
bin/magento config:set carriers/tradeaze/sallowspecific 1
bin/magento config:set carriers/tradeaze/specificcountry GB

# API mode: 'test' targets the Tradeaze staging API
# (https://stage-api.tradeaze.app), 'live' targets production.
bin/magento config:set tradeaze_api/general/api_mode "${TRADEAZE_API_MODE:-test}"

if [ -n "${TRADEAZE_API_TOKEN:-}" ]; then
    # Encrypted via the field's backend model.
    bin/magento config:set tradeaze_api/general/api_token "$TRADEAZE_API_TOKEN"
    echo ">> API token applied from dev/.env."
else
    echo ">> NOTE: TRADEAZE_API_TOKEN is empty in dev/.env — the module treats"
    echo ">>       the integration as disabled until a token is configured."
fi

# On-site messaging. Off by default for merchants (config.xml), but a dev
# store wants it visible: these render the Tradeaze delivery message on the
# product page and in the basket, via Block\OnSiteMessaging.
bin/magento config:set tradeaze_api/messaging/pdp_messaging_enabled 1
bin/magento config:set tradeaze_api/messaging/basket_messaging_enabled 1

# Minutes trimmed off the API's cut-off time before a slot is offered. The
# shipped default is 15; stated explicitly so the dev store does not silently
# drift if the default changes.
bin/magento config:set tradeaze_api/delivery/delivery_cutoff_time_buffer 15

# The ValidateGeoNames backend model runs here and requires GB GeoNames
# data (imported by install-magento.sh) before it allows enabling.
bin/magento config:set tradeaze_api/general/enabled 1

bin/magento cache:flush >/dev/null
echo ">> Tradeaze configuration applied."
