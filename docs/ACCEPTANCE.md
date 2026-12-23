# Local acceptance review

## Pre-publication checks

The local audit used Docker Compose on Linux, PHP 8.3.38, Apache 2.4.72 and MariaDB 11.4.14. The application and test code under review is at `cf9a88b`. The later documentation and screenshot commits do not change that code.

| Check | Status | Evidence |
|---|---|---|
| Database upgrade | PASS | Applied 002 to the 120-product demo schema, reran migrations, verified both migration records and all 120 rows. Reconciliation returned an empty array. |
| API regression | PASS | The first test reproduced a reservation and HTTP 201 for a direct order with an explicit null external ID. The corrected handler returns 422. The tests also check null movement reasons, unchanged balances and reuse of the rejected key for a valid submission. |
| Fresh setup | PASS | A new local clone with an isolated project name, new volumes and port 18198 passed `make setup`. The HTTP probe also failed as expected with the web server absent. |
| Web root | PASS | The healthy application returned 200 for /health and 404 for /.env, /.git/config, /composer.json, /src/Application/Orders.php and /var/log. |
| Dependencies | PASS | Composer validated the manifest with a missing-license warning. The locked dependency audit reported no known advisories. |
| PHP and static checks | PASS | The clean clone ran 49 PHPUnit tests with 879 assertions. PHPStan level 5 reported zero errors. PHP-CS-Fixer proposed no changes across 35 files. |
| Concurrent operations | PASS | A separate run produced 13 tests and 150 assertions. Two buyers requesting four of five units produced one reservation and one rejection. The final state was 5 physical, 4 held and 1 available. |
| OpenAPI and Chromium | PASS | All 32 operations were exercised. The workflow suite checked shared sessions, 44 sortable columns in both directions, mobile navigation at 375 px and the workflows in [Testing](TESTING.md). Both the test and demo reconciliations returned empty arrays. |
| Hosted CI | NOT_TESTED | No repository was published and no hosted run was observed. |

In an earlier checkout, the audit created the clone root with mode 0700. CLI setup succeeded but Apache returned 403 and the contract runner could not read JSON. Apache reported AH00529. Granting traversal on the temporary checkout restored HTTP access. Setup now checks Apache directly. A normal clone in a separate project was used for the final run.

## Historical local verification · R5

The 2026-12-23 working tree based on `60c3996` was tested in isolated Docker Compose projects with no published ports. The base commit alone does not include these changes. The application used PHP 8.3.38, Apache 2.4.72 and MariaDB 11.4.14. Tests used the dedicated test schema.

| Check | Observed result |
|---|---|
| PHP | `make demo` and `make test analyse lint` passed. PHPUnit ran 47 tests with 847 assertions. PHPStan level 5 found no errors. PHP-CS-Fixer proposed no changes in 35 files. Composer still warns about the missing license. |
| Order input | An object with numeric keys initially produced a reserved order. It now returns 422 before replay lookup, with no new order, movement, hold, audit entry or key. The corresponding array succeeds. |
| Upgrade | Product POST and PATCH on schema 001 returned their original data after two migration runs without changing the product, event or key counts. GET returned version 1, a new conditional PATCH returned 2 and a new POST returned 1. |
| Editing | Chromium dropped the reply after a two-tab merge. The first submission got a version conflict, the merge succeeded and Save replayed the merged payload. Both successes returned version 3. The separate same-field conflict remained visible. |
| Shipping | Invalid keys produced zero transport attempts for a confirmed order. A valid boundary key reached the provider once. |
| Concurrency | Three local rounds of eight scenarios with overlapping SQL included 20 buyers for 10 units. Each round had ten reservations and ten stock refusals. Reconciliation found no discrepancies. |
| Apache and Chromium | Five consecutive runs of `make acceptance` passed on a fixed copy. Each verified all 32 documented operations, delayed detail reads, exact CSV report contents and a clean final inventory reconciliation. |

A separate clean copy of 89 public files passed setup, demo and the PHP checks. Its first acceptance run timed out waiting for the login form after logout while another Chromium suite ran on the same host in a separate Compose project. The cause was not established. With the other project stopped, the same copy passed the full suite including logout, sign-in and shared sessions. Run the suites sequentially. The five-run result does not establish reliability under parallel host load.

During development, delayed product reads reproduced the previous reactivation timeout. A separate run failed while checking a CSV download although the database contained all three errors. The test now waits for the full report. An intermediate browser run also saw a 500 on a list refresh while the mounted test copy was being updated. The cause was not established. The final stability checks use a fixed copy. See [Testing](TESTING.md) for reproduction. Hosted GitHub Actions remains unverified.

## Historical local verification · R3

The 2026-12-23 working tree based on `60c3996` included uncommitted changes at the time of that review. The base commit alone does not reproduce these results. Local Docker checks used PHP 8.3.38, Apache 2.4.72, MariaDB 11.4.14 and the dedicated test database. The isolated Compose project used its own images and no published application port.

| Check | Observed result |
|---|---|
| PHPUnit 12.5.50 | 44 tests, 778 assertions. Unit 4/120, integration 19/170, functional 8/338, concurrency 13/150 |
| PHPStan level 5 and PHP-CS-Fixer | Zero analysis errors and zero changes across 35 files. Composer validation warns about the undecided license |
| Apache and Chromium | All 32 documented operations, invalid JSON types, stale versions, two-tab product editing, local icon, roles and business workflows |
| Database | Upgrade applied to 133 existing test products, all starting at version 1. A second migration run preserved the data. Empty-schema installation also exercised by test reset |
| Fault handling | Pending sale and stock shortage, declined status after local reservation, stale worker log, token audit rollback and second CSV chunk timeout |

See [Testing](TESTING.md) for the scope. Hosted GitHub Actions remains unverified.

## Historical results before R3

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

### Historical role visibility follow-up

PASS. The full run produced 33 tests and 567 assertions. Chromium checked the shared session across two tabs, manager and viewer controls, admin job retry and mobile navigation. The API contract covered 32 operations. PHPStan and style checks passed and test inventory reconciliation returned an empty array.
