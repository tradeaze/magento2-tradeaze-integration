#!/usr/bin/env bash
#
# End-to-end acceptance test for the Tradeaze carrier against the local mock
# API. Proves the whole chain: a seeded product goes in the basket, the carrier
# calls the Tradeaze API, the response is parsed into shipping rates, and the
# OUTGOING payload carries the right pickup postcode, dimensions and weight.
#
# Asserting the outgoing payload is the point. A test that only checks a rate
# appeared would pass even if the module sent empty strings for the pickup
# address, which is exactly what an unseeded store does.
#
# Requires the docker compose stack (it reads the DB and the mock's log).
#
#   ./dev/scripts/acceptance-test.sh              # the default lane
#   LANE=2.4.9 ./dev/scripts/acceptance-test.sh   # a specific lane
#
# Ports, install directory and compose project all come from the lane's file
# in dev/versions/, so this needs no arguments to target either store.

set -uo pipefail

DEV_DIR="$(cd "$(dirname "$0")/.." && pwd)"
LANE="${LANE:-2.4.8}"
VERSION_ENV="$DEV_DIR/versions/${LANE}.env"
[ -f "$VERSION_ENV" ] || { echo "ERROR: no lane file at $VERSION_ENV" >&2; exit 1; }
set -a
# shellcheck disable=SC1090
. "$VERSION_ENV"
set +a

BASE_URL="${1:-http://localhost:${HTTP_PORT:-8080}}"
BASE_URL="${BASE_URL%/}"
COMPOSE="docker compose -f $DEV_DIR/docker-compose.yml --env-file $VERSION_ENV"
MAGENTO="$COMPOSE exec -T -u www-data -w /var/www/html/dev/${MAGENTO_DIR_NAME:-magento} web bin/magento"
MOCK_URL="${MOCK_URL:-http://localhost:${MOCK_PORT:-8081}}"
MOCK_INTERNAL="${MOCK_INTERNAL:-http://tradeaze-mock}"
SKU="${SKU:-TRADEAZE-TEST-02}"

fail() { echo "ERROR: $*" >&2; exit 1; }

# python3 parses the mock's request log. The storefront checks in
# smoke-test.sh remain curl-only; this script is the heavier sibling.
command -v python3 >/dev/null || fail "python3 is required by this script"
command -v docker  >/dev/null || fail "docker is required by this script"

# SKU is overridable from the environment and is interpolated into a SQL
# string below. The mysql CLI has no placeholders, so constrain it to the
# characters a Magento SKU can legitimately use before it gets anywhere near
# a query.
[[ "$SKU" =~ ^[A-Za-z0-9_-]+$ ]] || fail "SKU may only contain letters, digits, hyphen and underscore: $SKU"

# Query the dev store's database. stderr is deliberately NOT discarded: a
# connection or auth failure must look different from "no rows matched".
#
# Takes a literal SQL string. There is no placeholder support here, so callers
# must never interpolate unvalidated input — see the SKU guard above.
q() {
    # MYSQL_PWD rather than -p so the client does not print an insecure-password
    # warning on every call, which would otherwise drown the stderr we want.
    $COMPOSE exec -T -e MYSQL_PWD=db db mysql -udb db -N -B -e "$1" | tr -d '\r'
}

echo ">> [1/6] Point the module at the mock API and disable the quote cache"
# The quote cache is keyed on a sha256 of the request body, so without this a
# second run asserts against a cached response rather than a fresh call.
$MAGENTO config:set tradeaze_dev/mock/url "$MOCK_INTERNAL" >/dev/null \
    || fail "could not set the mock URL"
$MAGENTO config:set tradeaze_api/general/api_token "MOCK-TOKEN" >/dev/null \
    || fail "could not set the API token"
$MAGENTO cache:disable tradeaze >/dev/null
$MAGENTO cache:flush >/dev/null

echo ">> [2/6] Assert the fixtures are in place before blaming the carrier"
$MAGENTO tradeaze:dev:seed --verify >/dev/null || fail "fixture verification failed; run tradeaze:dev:seed"

echo ">> [3/6] Reset the mock's request log"
curl -sS -X DELETE "$MOCK_URL/__requests" >/dev/null || fail "mock API not reachable at $MOCK_URL"

PRODUCT_ID="$(q "SELECT entity_id FROM catalog_product_entity WHERE sku='$SKU';")"
[ -n "$PRODUCT_ID" ] || fail "seeded product $SKU not found"

COOKIES="$(mktemp)"
trap 'rm -f "$COOKIES"' EXIT
CURL=(curl -ksS --max-time 180 -b "$COOKIES" -c "$COOKIES")
FORM_KEY_RE='name="form_key"[^>]*value="([^"]+)"'

form_key_from() {
    local body="$1"
    [[ "$body" =~ $FORM_KEY_RE ]] && printf '%s' "${BASH_REMATCH[1]}"
}

echo ">> [4/6] Add the seeded product to the basket"
# Storefront pages are served from the full page cache and set no cookies, so
# the session and form key must come from an uncacheable page.
cart="$("${CURL[@]}" -f -L "$BASE_URL/checkout/cart/")" || fail "cart page did not render"
form_key="$(form_key_from "$cart")"
[ -n "$form_key" ] || fail "could not extract a frontend form key"

"${CURL[@]}" -f -o /dev/null -L \
    --data-urlencode "form_key=$form_key" \
    --data-urlencode "product=$PRODUCT_ID" \
    --data-urlencode "qty=1" \
    "$BASE_URL/checkout/cart/add/product/$PRODUCT_ID/" \
    || fail "add-to-cart request failed"

cart="$("${CURL[@]}" -f -L "$BASE_URL/checkout/cart/")"
[[ "$cart" == *"Tradeaze Test Product"* ]] || fail "the seeded product is not in the basket"
form_key="$(form_key_from "$cart")"

echo ">> [5/6] Request a shipping estimate for a GB address"
q "DELETE FROM quote_shipping_rate;" >/dev/null || fail "could not clear previous shipping rates"
# NB: the estimator reads estimate_postcode / estimate_city, not postcode/city.
"${CURL[@]}" -f -o /dev/null -L \
    --data-urlencode "form_key=$form_key" \
    --data-urlencode "country_id=GB" \
    --data-urlencode "estimate_postcode=SW1A 1AA" \
    --data-urlencode "region_id=" \
    "$BASE_URL/checkout/cart/estimatePost/" \
    || fail "shipping estimate request failed"

rates="$(q "SELECT code FROM quote_shipping_rate WHERE carrier='tradeaze';")"
[ -n "$rates" ] || fail "no Tradeaze shipping rates were collected (carrier returned nothing)"
echo "   Tradeaze methods offered:"
echo "$rates" | sed 's/^/     - /'

echo ">> [6/6] Assert the outgoing payload the module sent to the API"
requests="$(curl -sS -f "$MOCK_URL/__requests")" || fail "could not read the mock's request log"
if ! python3 - "$requests" <<'PY'
import json, sys

requests = json.loads(sys.argv[1])
quotes = [r for r in requests if r.get('path', '').startswith('/v1/deliveries/quote')]
if not quotes:
    sys.exit("ERROR: the module never called the Tradeaze quote endpoint.")

body = quotes[-1]['body']
problems = []

if quotes[-1].get('apiKey') != 'MOCK-TOKEN':
    problems.append(f"x-api-key header was {quotes[-1].get('apiKey')!r}")

pickup = (body.get('pickup') or {}).get('postcode')
if pickup != 'E1 6AN':
    problems.append(f"pickup postcode was {pickup!r}, expected 'E1 6AN' from the seeded source")

dropoff = (body.get('dropoff') or {}).get('postcode')
if dropoff != 'SW1A 1AA':
    problems.append(f"dropoff postcode was {dropoff!r}")

items = body.get('items') or []
if not items:
    problems.append("no items were sent")
else:
    item = items[0]
    for field in ('length', 'width', 'height', 'weight'):
        value = (item.get(field) or {}).get('value')
        if not value:
            problems.append(f"item {field} was {value!r}; the size/weight category did not resolve")

if problems:
    sys.exit("ERROR: outgoing payload is wrong:\n  - " + "\n  - ".join(problems))

item = items[0]
print("   pickup   :", pickup)
print("   dropoff  :", dropoff)
print("   item     : {}x{}x{} {}, {} {}".format(
    item['length']['value'], item['width']['value'], item['height']['value'],
    item['length']['unit'], item['weight']['value'], item['weight']['unit']))
PY
then
    exit 1
fi

echo ">> Acceptance test passed (Magento ${MAGENTO_VERSION:-?}):"
echo ">>   basket -> carrier -> Tradeaze API -> collected rates."
