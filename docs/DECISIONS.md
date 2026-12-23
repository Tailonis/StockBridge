# Decision record

| Choice | Reason | Cost |
|---|---|---|
| One PHP application, one database | Inventory, order, audit and replay records commit together. HTTP and cron reuse the same business operations. | Scaling and deployment are coupled. |
| mysqli with bound statements | Lock semantics and affected-row tests stay visible. PHP 8.3 provides execute_query and native mysqlnd results. | Services own explicit mapping and query code. |
| Integer quantities and exact SQL money | Avoid rounding while preserving per-line snapshots. USD is the only settlement currency. | More currencies require explicit scale, exchange and rounding policies. |
| Materialized balances plus immutable deltas | Fast reads and transactional writes with independent reconstruction. | Additional writes and reconciliation work. |
| READ COMMITTED and deterministic locks | Serializes competing writers for the same stock with less range contention. | Separate dashboard queries can see different commits. |
| Unique keys and saved results | Handles response loss without repeating business operations. | A busy key waits. Retention and provider identities must be managed. |
| SQL queue and cron | Uses the existing transactional store and supports lease recovery with SKIP LOCKED. | Polling, history growth and potential replay after lease expiry. |
| Provider interface, concrete internal services | HTTP providers vary in syntax and failure behavior. Internal callers share a small explicit database dependency. | Additional providers need mapping and selection code. |
| Native cURL, fgetcsv, sessions, password functions | These cover demo requirements without runtime packages. | More responsibility for boundaries and validation. |
| PHPUnit 12, PHPStan 2, PHP-CS-Fixer 3 | Process-driven regression tests, type checks and reproducible style under the locked PHP 8.3 dependency graph. | Development tooling increases install size. |

The repository deliberately contains no deployment license decision. Composer reports the absent license field during validation.
