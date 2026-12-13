# Development-only tooling

**Nothing in this directory is part of the plugin.**

The plugin itself is `src/` plus the root `composer.json` — that is all a
merchant's `composer require` delivers (enforced by the root
`.gitattributes` `export-ignore` rules; verify with `git archive HEAD | tar -t`).

This directory exists so plugin developers can run a real Magento store to
develop and test against:

| Path | Purpose |
|---|---|
| `setup.sh` | One-command entrypoint; `--magento <version>` picks a lane |
| `versions/` | One file per Magento version ("lane"): PHP, services, ports |
| `Dockerfile`, `docker-compose.yml` | The web, database, search and mock API containers |
| `scripts/install-magento.sh` | In-container install: Magento + this module + fixtures |
| `scripts/configure-tradeaze.sh` | Re-apply plugin config from `dev/.env` |
| `scripts/refresh.sh` | Clear generated code and caches after a module change |
| `scripts/smoke-test.sh` | Storefront + admin HTTP checks |
| `scripts/acceptance-test.sh` | Basket → carrier → mock API → rates, asserting the payload |
| `fixtures/` | `Tradeaze_DevFixtures`: `bin/magento tradeaze:dev:seed` and the mock API switch |
| `mock-tradeaze/` | Local stand-in for the Tradeaze API |
| `phpunit/` | Standalone PHPUnit config for the module's unit tests |
| `.env.example` | Template for git-ignored `dev/.env` (staging API token etc.) |
| `magento*/` | The installed dev stores — git-ignored, never committed |

See [docs/development.md](../docs/development.md) and
[docs/testing.md](../docs/testing.md).
