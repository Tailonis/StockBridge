# Test strategy

Run `make setup` and then `make test`. Direct equivalents are in the [README](../README.md). The shell wrapper sets APP_ENV=test, recreates a dedicated MariaDB schema, seeds it, starts a loopback PHP HTTP server inside the app container on port 8011, runs PHPUnit and stops that server. The Unit suite skips the database reset. The normal development worker never uses the test database.

Run suites individually with `make test-unit`, `make test-integration`, `make test-functional` and `make test-concurrency`. Run them sequentially. The shared test schema and local port intentionally support one suite runner. PHPUnit Bootstrap refuses a non-test environment. DatabaseCase checks SELECT DATABASE(). Explicit rebuild is `docker compose exec -T -e APP_ENV=test app php bin/console test:reset --confirm`. Both APP_ENV and the database name are checked before DDL. Test data on testdb tmpfs is disposable. No development-volume reset is provided.

| Layer | Evidence |
|---|---|
| Unit | Decimal and integer validation, transition matrix, provider mapping and delay policy |
| Integration | InnoDB constraints, immutable movements, reconciliation, snapshots, rollback, expiry, leased jobs, retries, provider HTTP failures, shipments and streaming CSV |
| Functional | Real HTTP against the same entry point, cookies, CSRF, permissions, API replays, CSV download and sync |
| Concurrency | Independent PHP child processes, each with its own MariaDB connection and pipe barrier. Children signal readiness before the parent releases them. Assertions read final committed balances and compare the ledger after every test. |

The expired shipping test also holds a balance lock beyond the deadline in another connection. Worker death is simulated by abandoning a claimed lease. CSV restart uses a simulated persisted checkpoint. Provider response loss uses a 503 after acceptance. Provider timeout uses a delayed real HTTP response with a shorter test timeout. The mock is local and uses deterministic business values. The failed job log during retry-budget tests is intentional.

`make lint` checks Composer metadata, syntax and PSR-12 rules through PHP-CS-Fixer without a cache. `make analyse` runs PHPStan level 5 on application PHP, the entry point, seeds, mock and CLI. PHPUnit tests are executed and linted separately. The GitHub workflow uses read-only repository permission and the same Compose commands. Local checks cannot attest to a hosted CI run.

For operational diagnostics inspect `docker compose ps`, `docker compose logs app worker cron`, `/health` and the [job recovery procedure](ARCHITECTURE.md). Run `make setup` after a failed dependency install. A migration error needs inspection before replay. See [database recovery](DATABASE.md).

## Browser and OpenAPI acceptance

Run `make acceptance` or `sh bin/acceptance` from the repository root after setup. Use a POSIX shell on a Docker host, for example Linux or WSL. The additional image includes Python, the Debian Chromium driver, Selenium, Requests and openapi-core. These tools run only during acceptance. The application keeps its plain PHP and vanilla JavaScript stack.

The script starts a disposable Apache instance with APP_ENV=test and no published ports. It resets stockbridge_test before each suite. The test runner shares the Apache network namespace, mounts only docs and tests read-only and uses a temporary browser profile. The test worker processes uploads in the same Apache container. Do not run the benchmark or PHPUnit concurrently. The cleanup trap stops the test instance. No development volumes are removed.

[contract.py](../tests/Acceptance/contract.py) loads OpenAPI 3.1, authenticates through a real session, generates a short-lived test fixture in the isolated schema and exercises each operation with a bearer token. It validates the request, response, declared status, correlation header and coverage set. For intentionally invalid requests it validates the error response. CSV uses a UTF-8 deserializer. Unexpected fields in a resource row, an undeclared operation or a missing example for a new documented operation fail the check.

[browser.py](../tests/Acceptance/browser.py) drives Chromium against the real application. It uses the following action matrix.

| Surface | Checks |
|---|---|
| Authentication | Invalid credentials, successful login, sign out, administrator, manager and viewer visibility |
| Dashboard | Pending orders, failed syncs, low stock, clear filters, latest order detail, order list, sync history and new order |
| Products | Failed request and Retry, create, search, no matches, edit, price change, deactivate, reactivate, condition and active filter, next and previous page |
| Inventory | Receive, negative adjustment, transfer, warehouse selection, product link and movement history |
| Orders | Add and remove a line, create pending or reserved, open referenced product, reserve, confirm, ship, deliver, return and cancel |
| Marketplaces and shipments | Pull orders and push stock for both accounts, sync history and shipment-to-order link |
| Imports | Incorrect delimiter, validation error, corrected header parsing, dry run, apply, refresh, accepted and rejected counters and actual CSV downloads |
| Jobs, audit and settings | Dismiss and confirm retry, observe completion, audit search, dismiss and confirm token creation |
| Shared controls | Refresh, both sort directions on every visible sortable header, status selections, mobile menu and all ten main routes at 375 px |

The browser checks navigation, cell values, visible state and JavaScript or CSP errors. Column checks verify that the application requests each sort direction and renders the result. They do not independently reproduce MariaDB collation for each column. A physical phone, other browser engines, every possible field combination and assistive technologies remain outside the automated matrix.
