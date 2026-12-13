# Development

This repo ships a self-contained development environment for working on the
module against a real Magento Open Source store (2.4.7, 2.4.8 or 2.4.9), plus
CI that runs the unit tests and coding-standard checks on every push and pull
request.

Everything installs from the [Mage-OS composer mirror](https://mage-os.org/distribution/#mirror)
(`https://mirror.mage-os.org`), so **no `repo.magento.com` auth keys are needed**.
(Note: `repo.mage-os.org` is the separate Mage-OS *distribution* repo — the
mirror at `mirror.mage-os.org` is the one that serves verbatim `magento/*`
Open Source packages.)

## Local dev store — one command

Prerequisites: [Docker](https://docs.docker.com/get-docker/) with the compose
plugin (Docker Desktop includes it). Give Docker at least ~6 GB RAM and
~10 GB disk — OpenSearch plus Magento need it. On Linux hosts, OpenSearch also
needs `sudo sysctl -w vm.max_map_count=262144` before the first run (Docker
Desktop on macOS/Windows already sets this inside its VM).

```bash
git clone git@github.com:tradeaze/magento2-tradeaze-integration.git
cd magento2-tradeaze-integration
./dev/setup.sh
```

That is the whole setup. Pick a Magento version with `--magento <version>`
(see [testing.md](testing.md) for lanes); the script then:

1. Starts the stack for the chosen lane. The default (2.4.8) is PHP 8.3,
   MariaDB 10.6 and OpenSearch 2.19; `--magento 2.4.9` uses PHP 8.4, MySQL
   8.4 and OpenSearch 3. See `dev/versions/`.
2. Installs the lane's Magento Open Source release into a git-ignored
   directory (`dev/magento/` for 2.4.8, `dev/magento-<version>/` otherwise).
3. Bind-mounts this repo's `src/` into the store at
   `app/code/Tradeaze/ApiIntegration` — Magento's standard module-dev
   layout — so your edits in `src/` are live immediately. (A composer
   path-repo *symlink* is deliberately not used: Magento's template path
   validator rejects template files whose real path resolves outside the
   Magento root, so symlinked modules 500 on any page that renders their
   templates.)
4. Skips Luma sample data. The store is lean by default — the Tradeaze
   fixtures are the whole catalogue. Set `DEPLOY_SAMPLE_DATA=1` in a lane
   file for the full Luma catalogue.
5. Runs `bin/magento inventory-geonames:import GB` — required: the module's
   `ValidateGeoNames` backend model refuses to enable the integration until
   GB GeoNames data exists.
6. Enables `Tradeaze_ApiIntegration`, runs `setup:upgrade`, switches to
   developer mode, disables admin 2FA, enables the carrier, applies your
   API settings from `dev/.env` and seeds the Tradeaze fixtures.

When it finishes it prints the storefront URL and admin credentials
(`/admin`, `admin` / `Admin123!`).

Every step is idempotent — re-running `./dev/setup.sh` on an existing store
is safe and fast.

## Configuring against the Tradeaze staging API

Plugin credentials live in `dev/.env`, which is **git-ignored** — never
commit real tokens. The first `./dev/setup.sh` run creates it from
[`dev/.env.example`](../dev/.env.example):

```bash
# dev/.env
TRADEAZE_API_MODE=test      # 'test' = staging API (stage-api.tradeaze.app)
TRADEAZE_API_TOKEN=<your staging token>
```

Apply changes to a running store with:

```bash
docker compose -f dev/docker-compose.yml --env-file dev/versions/2.4.8.env \
    exec -T -u www-data web bash /var/www/html/dev/scripts/configure-tradeaze.sh
```

The token is stored through Magento's encrypted config backend, and the
`test` mode points all module API calls at `https://stage-api.tradeaze.app`.
To switch between staging and the local mock API, see
[testing.md](testing.md#mock-api-or-real-api-which-one-you-are-on-and-how-to-switch).

## Day-to-day workflow

The module is bind-mounted into `app/code` and the store runs in developer
mode, so most PHP changes in `src/` apply immediately. After changing a
constructor or any `etc/` XML, run `./dev/scripts/refresh.sh`; after adding a
schema or data patch, run `bin/magento setup:upgrade`. See
[testing.md](testing.md#the-fast-loop-when-changing-module-code).

To check a running store is healthy (storefront + admin + Tradeaze
config section — the same checks CI runs):

```bash
./dev/scripts/smoke-test.sh                          # 2.4.8 lane
./dev/scripts/smoke-test.sh http://localhost:8090    # 2.4.9 lane
```

To start a lane from scratch, remove its containers, volumes and install
directory, then set it up again:

```bash
docker compose -f dev/docker-compose.yml --env-file dev/versions/2.4.8.env down -v
rm -rf dev/magento
./dev/setup.sh
```

## Unit tests and coding standards

The repo's own `composer.json` pulls the Magento framework packages needed
by the unit tests as `require-dev` dependencies from the Mage-OS mirror —
no store required:

```bash
composer update              # in the repo root
composer test:unit           # PHPUnit, module unit tests (standalone)
composer test:unit-fixtures  # PHPUnit, dev-fixtures module
composer test:unit-all       # both suites
composer test:phpcs          # phpcs, Magento2 standard (phpcs.xml)
```

There are two PHPUnit configs for the same module tests, differing only in
bootstrap:

- `src/Test/Unit/phpunit.xml` uses Magento's own `dev/tests/unit` bootstrap
  and therefore only runs from inside an installed store, i.e. against the
  dev store where this module is mounted into `app/code`.
- `dev/phpunit/module-unit.xml` uses the repo's own bootstrap and runs
  against composer dependencies alone. This is the one CI uses, because
  installing Magento just to run unit tests would cost ~30 minutes a job.

`config.platform.php` is pinned to `8.2.0`, the lowest supported runtime, so
local resolution cannot silently depend on a newer PHP than merchants have.
Each CI matrix job unsets it, so every PHP version resolves its own
dependency set.

## CI

[`.github/workflows/ci.yml`](../.github/workflows/ci.yml) runs on every push
and pull request:

- **unit-tests** — a matrix across PHP 8.2, 8.3 and 8.4. Each job unsets
  `config.platform.php`, runs `composer update` (Magento packages from the
  Mage-OS mirror, cached), then both unit suites. `ext-ftp` is required:
  `magento/framework` 103.0.8+ depends on it, and without it composer
  silently resolves back to 103.0.7-p10, which caps at PHP 8.3.
- **phpcs** — `composer validate --strict` plus `vendor/bin/phpcs` against
  the repo's `phpcs.xml` (Magento2 standard).

No full Magento installation happens in these jobs; they only install
composer packages, which keeps them to a few minutes with a warm cache.

The slower [`dev-store-smoke.yml`](../.github/workflows/dev-store-smoke.yml)
boots a full store for every lane (~30 minutes). It runs weekly, on demand,
when the dev environment changes, and on pull requests touching `src/` — the
carrier is what the acceptance test exists to protect, so it has to run when
the carrier changes.

## Test fixtures and the mock API

A fresh Magento store cannot produce a Tradeaze rate, so the dev store adds
two things, both under `dev/` and never shipped:

- `Tradeaze_DevFixtures` — `bin/magento tradeaze:dev:seed` gives the default
  source a real GB address and creates the fixture products; `--verify`
  checks that state without writing.
- `dev/mock-tradeaze/` — a local stand-in for the Tradeaze API that records
  every request, so `dev/scripts/acceptance-test.sh` can assert what the
  module sent.

How to run each test layer, add a lane for a new Magento release, switch
between the mock and the staging API, and the rules that keep the suite
honest are in [docs/testing.md](testing.md).

## Repo hygiene for merchants

Merchants install this repo via composer, so the whole repo would land in
their `vendor/` directory. [`.gitattributes`](../.gitattributes) marks the
dev environment (`dev/`), CI (`.github/`), docs, and tests as
`export-ignore`, so composer dist archives (and GitHub source archives)
contain only what the module needs at runtime. Note: installs that composer
performs from *source* (git clone) still contain everything; dist installs
(the default for tagged releases) are clean.
