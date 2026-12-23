# StockBridge

[![StockBridge CI](https://github.com/Tailonis/StockBridge/actions/workflows/php.yml/badge.svg?branch=main)](https://github.com/Tailonis/StockBridge/actions/workflows/php.yml)

StockBridge manages new and refurbished networking equipment across three warehouses. Sales staff can reserve several items together, ship an order once and trace every unit through an append-only movement ledger. Two fictional marketplaces and a carrier run over local HTTP.

**Start a review with `make setup`, then `make demo`.** The [race tests](tests/Concurrency/RaceTest.php) put independent buyers behind a barrier. The [order service](src/Application/Orders.php) shows where stock is locked, deducted and restored. The [demo guide](docs/DEMO.md) covers seven business failures.

![StockBridge dashboard captured from the local application](docs/dashboard.png)

## Run locally

Install Docker with Compose v2 or later. The first build downloads images and locked PHP packages. No host PHP, Composer, JavaScript build or external account is required. From the repository root run `make setup` or use these commands on Linux, macOS or Windows with Linux containers.

```sh
docker compose up --build -d
docker compose exec -T app sh bin/setup
```

Open [localhost:8187](http://localhost:8187). Setup installs dependencies, migrates, seeds an empty database, enables scheduling and prints `[]` when inventory reconciles. Setup also checks Apache over HTTP. A new installation can show an unhealthy app until setup finishes. On Linux the checkout directory must be traversable by the container web user. If Apache reports AH00529, check the bind mount permissions. Run setup again after pulling changes. On an existing installation, apply the product version migration with `make migrate` before editing products, then restart the worker to load updated PHP code. To use another port, copy `.env.example` to `.env` and change `APP_PORT` before starting.

| Login | Local password | Access |
|---|---|---|
| admin | BridgeDemo42! | Operations, token issuance and failed job retry |
| manager | BridgeDemo42! | Operations and personal token issuance |
| viewer | BridgeDemo42! | Read only |

All roles can browse the same sections, including purchase costs and audit history. Select the role in the top bar to review permissions. Tabs in one browser profile share a session. Use separate profiles to compare roles side by side.

Follow the [15-minute manual verification plan](docs/MANUAL_QA.md) to check permissions, move stock between warehouses and trace an order through fulfillment and return.

Seed data includes 120 products across six categories, 120 orders, 360 opening receipts, reservations, shipments, a simulated failed job and two accounts. Timestamps are relative to setup. Cron can immediately add orders and change counts.

## Try the API

Generate a local admin token in Settings or use the shell example below. Use a fresh key per operation and reuse it after a lost response.

```sh
TOKEN=$(docker compose exec -T app php bin/console token)
BASE=http://localhost:8187/api/v1
curl -sS -H "Authorization: Bearer $TOKEN" "$BASE/products?limit=3"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: first-order' -d '{"customer":"Demo-01","warehouse_id":1,"items":[{"product_id":1,"quantity":2}],"reserve":true}' "$BASE/orders"
```

[API examples](docs/API.md) · [OpenAPI 3.1](docs/openapi.yaml) · [Business rules](docs/BUSINESS_RULES.md)

## Design

PHP 8.3 under Apache 2.4 serves a vanilla JS administration client and a JSON API. Plain PHP keeps the request lifecycle visible. Object-oriented mysqli exposes prepared queries, affected rows and transaction boundaries directly. MariaDB 11.4 supplies InnoDB row locks, foreign keys, exact decimals and conditional constraints. A single codebase also serves CLI workers and cron. Composer provides PSR-4 and development tools. The application has no runtime framework dependencies.

```mermaid
erDiagram
  PRODUCTS ||--o{ INVENTORY_BALANCES : stocked
  WAREHOUSES ||--o{ INVENTORY_BALANCES : store
  INVENTORY_BALANCES ||..o{ INVENTORY_MOVEMENTS : explain
  MARKETPLACE_ACCOUNTS |o..o{ ORDERS : source
  WAREHOUSES ||..o{ ORDERS : dispatch
  ORDERS ||--|{ ORDER_ITEMS : contains
  PRODUCTS ||--o{ ORDER_ITEMS : identifies
  ORDER_ITEMS ||--o| STOCK_RESERVATIONS : holds
  ORDERS ||--o| SHIPMENTS : ships
```

## Verification and operations

Run `make test analyse lint` for the PHP checks, then `make acceptance` for the browser and HTTP contract suite. The latter builds an isolated Linux test image containing Chromium, Selenium and openapi-core. It uses the running Compose stack, an ephemeral Apache container and the dedicated test schema. No host browser, Python installation or frontend build is required. See the [verification matrix](docs/ACCEPTANCE.md) and [test guide](docs/TESTING.md).

| Make | Shell equivalent |
|---|---|
| `make up` | `docker compose up --build -d` |
| `make migrate` | `docker compose exec -T app php bin/console migrate` |
| `make seed` | `docker compose exec -T app php bin/console seed` |
| `make test` | `docker compose exec -T app sh bin/test` |
| `make test-unit` | `docker compose exec -T app sh bin/test Unit` |
| `make test-integration` | `docker compose exec -T app sh bin/test Integration` |
| `make test-functional` | `docker compose exec -T app sh bin/test Functional` |
| `make test-concurrency` | `docker compose exec -T app sh bin/test Concurrency` |
| `make acceptance` | `sh bin/acceptance` on a Docker host with a POSIX shell |
| `make analyse` | `docker compose exec -T app vendor/bin/phpstan analyse` |
| `make lint` | `docker compose exec -T app sh bin/lint` |
| `make demo` | Run the full test command followed by `docker compose exec -T app php bin/console inventory:reconcile` |
| `make logs` | `docker compose logs -f` |
| `make down` | `docker compose down` |

Tests rebuild only the dedicated test schema. Development data and uploaded files persist across shutdowns. See [testing](docs/TESTING.md) for recovery and [performance](docs/PERFORMANCE.md) for actual query plans and the 100,000-row CSV run.

## Scope and provenance

This is an independent fictional portfolio application. Local row locks prevent overselling inside one database. Marketplace updates remain asynchronous, shipping labels may need reconciliation, and workers provide at-least-once execution. USD, one warehouse per order and full returns keep the business rules explicit. **Use only locally with fictional data.**

[Architecture](docs/ARCHITECTURE.md) · [Database](docs/DATABASE.md) · [Decisions](docs/DECISIONS.md) · [Limitations](docs/LIMITATIONS.md) · [Security](SECURITY.md) · [Review evidence](docs/ACCEPTANCE.md)

AI assisted implementation, test execution, self-review and documentation. See [the development record](docs/AI_ASSISTED_DEVELOPMENT.md). Licensing is undecided.
