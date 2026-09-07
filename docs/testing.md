# Testing this module

How to test a change, how to test against a new Magento release, and the rules
that keep the suite honest.

## The layers, and what each one actually proves

| Layer | Proves | Cost | Runs |
|---|---|---|---|
| Module unit tests | Logic in `src/` behaves, in isolation | seconds | every push, PHP 8.2–8.4 |
| Dev-fixture unit tests | The fixture data is internally valid | instant | every push |
| `phpcs` | Magento coding standard | seconds | every push |
| Fixture `--verify` | The store holds the state the carrier needs | seconds | dev-store workflow |
| Smoke test | Storefront and admin render | ~1 min | dev-store workflow |
| Acceptance test | Basket → carrier → API → collected rates | ~30 s | dev-store workflow |

The unit tests are mock-heavy by necessity, so they cannot tell you the carrier
works. The acceptance test can, and is the only layer that does.

## Running things locally

```bash
./dev/setup.sh                                # boot the default lane (2.4.8)
./dev/setup.sh --magento 2.4.9                # boot the 2.4.9 lane

composer test:unit-all                        # both unit suites
composer test:phpcs

./dev/scripts/refresh.sh                      # pick up module code changes
./dev/scripts/smoke-test.sh                   # storefront + admin
./dev/scripts/acceptance-test.sh              # the full carrier chain
LANE=2.4.9 ./dev/scripts/acceptance-test.sh   # against the 2.4.9 lane
```

The unit suites need no Magento install. Everything else needs the stack up.

## The fast loop when changing module code

`src/` is bind-mounted, so most edits are live with no action at all. Two kinds
are not, and both fail confusingly:

| Change | Symptom | Fix |
|---|---|---|
| A constructor signature | `TypeError`, or a console command missing from `bin/magento list` | stale generated interceptor |
| `di.xml`, `config.xml`, `system.xml`, layout XML | the change silently does nothing | cached configuration |

```bash
./dev/scripts/refresh.sh              # clear generated code + flush caches
LANE=2.4.9 ./dev/scripts/refresh.sh   # a specific lane
./dev/scripts/refresh.sh --test       # refresh, then smoke + acceptance
```

A full `setup:upgrade` is only needed when adding a module or a schema/data
patch.

## Lanes: testing a new Magento release

Each Magento version is a **lane** — one file in `dev/versions/` holding its
PHP version, service images, ports, install directory and compose project.
Lanes are fully separate, so two can run at once.

Adding a lane for a new release:

1. Copy the nearest existing `dev/versions/*.env` to the new version number.
2. Set `PHP_VERSION`, `DB_IMAGE`, `SEARCH_IMAGE` from that release's system
   requirements, and give it unused `HTTP_PORT` / `MOCK_PORT` values and its
   own `COMPOSE_PROJECT_NAME` and `MAGENTO_DIR_NAME`.
3. `./dev/setup.sh --magento <version>`.

   Pin `MAGENTO_VERSION` to the **latest patch release**, not the base version.
   Composer refuses to install a release carrying a published security
   advisory — 2.4.7 is blocked by `PKSA-db8d-773v-rd1n` — and the patched
   release is what merchants run anyway.
4. Add the version to the matrix in `.github/workflows/dev-store-smoke.yml`.

Read the requirements from the package metadata rather than release blogs,
which are often wrong:

```bash
curl -s https://mirror.mage-os.org/p2/magento/product-community-edition.json \
  | python3 -c "import json,sys; [print(v['version'], v['require']['php']) \
      for v in json.load(sys.stdin)['packages']['magento/product-community-edition'] \
      if v['version'].startswith('2.4.')]" | head
```

### Pitfalls found standing up the 2.4.9 lane

None of these are in the release notes, and the next release may hit them too.

- **The Mage-OS mirror is blocked by Magento's dependency-audit plugin.** It
  refuses to install when a package has a higher matching version on packagist
  than in a "private" repo, and it treats the mirror as private:
  `magento/magento-composer-installer` is 0.4.0 there and 0.5.0 on packagist,
  while Magento requires `>=0.4.0`. 2.4.8 never trips it because its skeleton
  ships a `composer.lock` and nothing is solved; the 2.4.9 skeleton has none.
  Pinning the root requirement does not help (the plugin scans the whole
  candidate pool), and disabling packagist does not either (the mirror only
  carries `magento/*`, so guzzle and symfony stop resolving). The install
  script `replace`s the plugin, which is defensible for a throwaway dev store
  pointed at a known mirror and nowhere else.
- **MySQL 8.4 enables binary logging by default**, MariaDB 10.6 does not.
  Magento creates stored functions during `setup:install`, so without
  `log_bin_trust_function_creators=1` the install dies with
  `SQLSTATE[HY000] 1419 You do not have the SUPER privilege`. The db service
  passes that flag; both images accept it.
- **`env.php` is written before the install finishes.** Guarding on the file
  alone makes a failed install look complete on the next run, leaving
  configuration with no schema. The guard checks for the `install.date` key.

## The fixtures

A fresh store cannot produce a Tradeaze rate: nothing carries
`tradeaze_enabled` with a size and weight category, and Magento's default
inventory source ships as country `US`, postcode `00000`, with street, city
and contact details `NULL`.

```bash
bin/magento tradeaze:dev:seed            # patch the source, create products
bin/magento tradeaze:dev:seed --verify   # assert state, write nothing
```

Seeding is idempotent and runs as part of `dev/setup.sh`. Four products are
created: three Tradeaze-enabled across different size and weight categories,
and one deliberately **not** enabled, so a mixed basket can be tested. They
appear in the *Tradeaze Fixtures* menu category and on the home page.

`bin/magento` commands in this document run inside the web container, from the
lane's Magento root. For the 2.4.8 lane:

```bash
docker compose -f dev/docker-compose.yml --env-file dev/versions/2.4.8.env \
    exec -u www-data -w /var/www/html/dev/magento web bash
```

## Mock API or real API: which one you are on, and how to switch

The dev store can point at either a local mock or the real Tradeaze staging
API. **A fresh store is on the real API**, and disabled until `dev/.env` holds
a token. **The acceptance test switches it to the mock** — it sets
`tradeaze_dev/mock/url`, a dummy `MOCK-TOKEN` and disables the `tradeaze`
cache — and leaves it there, so after one run the store stays on the mock
until you switch back.

### Which mode am I in?

Every seed and every `--verify` prints the resolved target, so the fastest
answer is:

```bash
bin/magento tradeaze:dev:seed --verify
# API target: MOCK — *.tradeaze.app requests are rewritten to http://tradeaze-mock ...
# API target: REAL API https://stage-api.tradeaze.app — live requests ...
# API target: REAL API https://stage-api.tradeaze.app — but the integration is disabled ...
```

That last line matters: with no token the carrier silently offers nothing, so
"no Tradeaze rate" means "no token" rather than anything about your change.

The underlying values, if you want them directly:

```bash
bin/magento config:show tradeaze_dev/mock/url    # a URL = mock, empty = real API
bin/magento config:show tradeaze_api/general/api_mode   # test = staging, live = production
```

`tradeaze_dev/mock/url` wins over everything: while it is set, every request to
`*.tradeaze.app` is rewritten to that host regardless of `api_mode`. It is also
visible in the admin under *Stores → Configuration → Services → Tradeaze Dev
Fixtures*.

### Switching to the real staging API

```bash
# 1. Put a real staging token in dev/.env
echo 'TRADEAZE_API_TOKEN=your-staging-token' >> dev/.env

# 2. Stop rewriting requests to the mock
bin/magento config:set tradeaze_dev/mock/url ""

# 3. Apply the token (re-reads dev/.env) and confirm test mode
bash /var/www/html/dev/scripts/configure-tradeaze.sh
bin/magento config:set tradeaze_api/general/api_mode test   # stage-api.tradeaze.app

# 4. Re-enable response caching if you want production-like behaviour
bin/magento cache:enable tradeaze
bin/magento cache:flush
```

Switching back is step 2 in reverse: set `tradeaze_dev/mock/url` to
`http://tradeaze-mock` and flush.

You need a **real staging token** for this — ask the Tradeaze team.

### What each mode actually proves

| | Mock | Staging API |
|---|---|---|
| Runs in CI, no credentials | yes | no |
| Deterministic | yes | no — depends on their environment |
| Outgoing payload is correct | **yes, asserted** | not asserted |
| Their request validation | no | yes |
| Auth / token handling | only that a header is sent | yes |
| Real vehicle availability and pricing | no — invented | yes |
| Real cut-off time behaviour | no — always generous | yes |
| Delivery creation semantics | shape only | yes |
| Inbound webhooks | no | needs a public URL (see below) |

So the mock is a **contract and wiring test**: it proves the module assembles
the right request, parses a well-formed response and collects rates. It does
not prove Tradeaze accepts that request. Use staging before releasing anything
that changes the payload, and the mock for everything else.

### Why the mock cannot reach a merchant install

Four independent barriers:

1. `.gitattributes` export-ignores `dev/`, so `composer require` ships no
   fixtures module at all.
2. `composer.json`'s `autoload.files` lists only `src/registration.php`.
   Magento discovers modules through autoloaded registration files, so even if
   `dev/` were present the module would never be registered.
3. The `Tradeaze\DevFixtures\` namespace is mapped under `autoload-dev`,
   which Composer ignores for dependencies — the class is not autoloadable in
   a merchant install.
4. Nothing in `src/` reads `tradeaze_dev/mock/url`.

So a stray `tradeaze_dev/mock/url` row in a restored database is inert: the
code that would read it is not installed. Point 2 also covers a
`--prefer-source` install, where `export-ignore` does not apply.

Activating it takes a deliberate act: copying the module into `app/code` and
running `setup:upgrade`.

### Inbound webhooks work in neither mode by default

`Webhook\Create` builds the callback URL from `web/secure/base_url`, so a
`localhost` store is unreachable from Tradeaze. Either expose the store through
a tunnel and set `base_url` to the tunnel host, or POST to the module's own
`webapi.xml` routes by hand to simulate `order.confirmed`, `order.updated`,
`drop_off.complete` and cancellation.

### The mock's request log

Every request is recorded and readable over HTTP:

```bash
curl -s http://localhost:8081/__requests | python3 -m json.tool   # 2.4.8 lane
curl -s -X DELETE http://localhost:8081/__requests                # reset
```

This is what the acceptance test asserts against, and the fastest way to see
exactly what the module sent.

## Rules

**Assert the outgoing payload, not just the outcome.** A test that only checks
a rate appeared passes against a store sending empty strings for the pickup
address — which is exactly what an unseeded store does. Assert what the module
*sent*.

**Never assert the shipping method code format.** It encodes the quoted
delivery date and is expected to change. Assert that a Tradeaze rate exists
and that the payload is right.

**Disable the `tradeaze` cache when testing quotes.** Responses are cached on a
hash of the request body, so an unchanged basket returns a stale response and
your change appears to do nothing.

**Mock responses must be time-relative.** `parseResponse()` filters on
`cutOffTime` and derives the method code from `windowStart`. Fixed dates
silently yield zero methods, and the carrier then returns `false` — which
looks like a broken fixture, not stale test data.

**Silent failure is the default.** `ClosestSourceResolver` catches every
exception and returns `null`; the carrier turns any failure into "no shipping
method". Nothing appears in the log. This is why `--verify` exists and why it
runs as its own CI step: a red there means the fixtures, a red in the
acceptance test means the carrier.

**Run `--verify` before blaming the carrier.** It is the cheap way to tell the
two apart.

**Clear generated code after changing a constructor.** Magento's interceptors
are generated from the old signature and `setup:upgrade --keep-generated`
preserves them, which surfaces as a `TypeError` or a command vanishing from
`bin/magento list`:

```bash
rm -rf generated/code/Tradeaze && bin/magento cache:flush
```

**Recreate containers after a rebase.** Git deleting and recreating a
bind-mounted directory leaves Docker's mount pointing at a dead inode, so the
directory looks empty inside the container: `docker compose ... up -d
--force-recreate`.

**Never let a console command construct heavy services directly.** Magento
builds the whole console command list when `bin/magento` starts — including
during `setup:install`. A command that injects catalog, inventory or store
services therefore has them constructed against a store that does not exist
yet, and the install dies reporting:

```
The default website isn't defined. Set the website and try again.
```

which says nothing about the command that caused it. Put the work in a
separate class and inject it as a `Proxy` (see `SeedCommand` and `SeedRunner`),
so nothing is built until the command actually runs. To confirm a third-party
module is the cause of an install failure, re-run with
`--disable-modules=Vendor_Module` — if the error changes or disappears, it is
yours.

**Earn compatibility claims.** Do not widen the supported Magento or PHP range
in the README or `composer.json` `suggest` until a lane for that version is
green. Package-level resolution passing is not the same as a working store.
