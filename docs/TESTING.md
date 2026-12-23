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
