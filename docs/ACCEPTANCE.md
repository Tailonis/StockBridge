# Local acceptance review

Environment used Ubuntu Linux, Docker 29.9.3, Compose 5.7.0, PHP 8.3.38, Apache 2.4.72 and MariaDB 11.4.14. The repeat review ran `make test` with 33 PHPUnit tests and 537 assertions. The application and the HTTP test server both use PHP 8.3. The separate concurrency run produced 8 tests and 51 assertions.

PASS refers to the named check only. NOT_TESTED marks an unverified broader claim even when a subset passed.

| Criterion | Status | Evidence or scope |
|---|---|---|
| Fresh checkout and README setup | PASS | During initial implementation a separate local Git clone with new Compose volumes on port 18187 ran make setup, dependency installation, migration, seed, analysis, lint and tests. Setup also ran against existing development volumes. |
| No external credentials | PASS | Local mock and app started without an environment file or provider keys. |
| Login, logout, CSRF and throttling | PASS | ApiTest exercises both credentials and rejection paths. IDE login succeeded. |
| Server roles | PASS | Viewer writes and manager job retry denied. Admin retry succeeded. |
| Nonnegative inventory | PASS | CHECK constraints rejected both negative on-hand and excess reserved quantities. |
| Overselling and duplicate orders | PASS | RaceTest verified two and eight buyers, duplicate keys and external IDs. |
| Multi-item rollback | PASS | Reversed line orders both rejected without partial changes. |
| Expiry and illegal transitions | PASS | Matrix, expired fulfillment race, lock crossing the deadline, expiry job and replay tests. |
| Monetary correctness | PASS | Exact snapshot of 4 × 0.29 remained 1.16 after repricing. |
| Marketplace recovery | PASS | Actual HTTP 429, 500, 503, invalid JSON, timeout and partial replay scenarios. |
| Replay safety for tested operations | PASS | Lease recovery, repeated order and shipment calls and CSV checkpoints. |
| Invalid CSV and reports | PASS | Bad header, mixed rows, quoted separator, BOM and report download. |
| Audit and reconciliation | PASS | Return event assertion, intentional uncommitted drift detected without repair and final CLI output `[]`. |
| Dashboard metrics | PASS | WorkflowsTest::testDashboard compares all seven values with direct SQL. |
| Main browser routes | PASS | Inspected dashboard, products, inventory, orders, marketplaces, shipments, imports, jobs, audit, settings, movements and sync history. Created an order in a clean clone. Tested search, product and stock dialogs. Inspected dashboard at 375 px. |
| Browser actions in Chromium | PASS | Selenium exercised each action type, including both CSV modes and report downloads, confirmations, cancelled dialogs, job retry and token generation. It clicked 44 sortable columns in both directions. |
| Other browsers and physical devices | NOT_TESTED | The mobile test emulates 375 px inside Chromium. |
| API operations | PASS | Functional suite exercised the documented routes, including bearer authentication, transitions and CSV. Apache curl verified confirmation, identical shipping replay, delivery and return on browser-created order 121. |
| OpenAPI 3.1 runtime checks | PASS | openapi-core checked successful requests and responses on all 32 operations plus selected error responses. The test compares coverage with the spec inventory. This is example coverage. Arbitrary input combinations remain outside this check. |
| SQL and file boundaries | PASS | Invalid sort rejected, source review of dynamic SQL, Apache returned 404 for /composer.json. |
| Repository contents | PASS | Reviewed staged paths and credential-like values. Only public fixtures are intended. IDE data, generated files, .env and vendor are ignored. |
| Unit, integration, functional and concurrency suites | PASS | PHPUnit full run and individual suite commands executed locally. |
| Static analysis, syntax and style | PASS | PHPStan level 5 clean, syntax checks passed, PHP-CS-Fixer found zero changes across 34 files. Composer validated with the intentional missing-license warning. |
| Locked PHP dependencies | PASS | Composer audit returned no advisories during the repeat review. |
| Hosted GitHub Actions | NOT_TESTED | No publication or hosted run. |
| Known limitations | PASS | [Scope and remaining risks](LIMITATIONS.md) reviewed alongside the implementation. |

Review priorities for the owner are transaction ordering, failure windows at provider boundaries, retention, token lifecycle and realistic large-data performance. No independent security assessment has been performed.
