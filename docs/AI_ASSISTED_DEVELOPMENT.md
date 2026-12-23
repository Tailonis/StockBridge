# AI-assisted development record

The owner specified the business domain, plain PHP stack, local-only integrations, testing objectives, UI direction and documentation requirements. AI generated the implementation, migration, Compose configuration, tests, fictional fixtures, interface and documentation. AI also ran local checks and performed self-review. No human code review or independent approval is recorded.

AI proposed the modular monolith boundaries, single-role user model, integer units, USD DECIMAL snapshots, deterministic balance ordering, READ COMMITTED, transactional replay records, advisory migration lock, expiring job leases and 200-record CSV checkpoints. The assumptions include one warehouse per order, full returns, a 30-minute reservation and a provider capable of returning the same label for an order reference.

## Findings and corrections

| Source | Finding | Correction and evidence |
|---|---|---|
| Environment inspection | Host PHP lacked mysqli and DOM | Verified dependencies and executed tests in the PHP 8.3 image. |
| PHPStan | Provider selection did not cover unknown account names | Added an explicit unsupported-account error. The level 5 scan completed without errors. |
| AI self-review | A product without any balance row was absent from low-stock reports | Start from active products and left join balances. WorkflowsTest::testEmptyProductIsLowAndSearchable covers the missing row. |
| AI self-review | A zero product ID could take the create branch in a patch because the code used a truth test | Distinguish null from zero. ApiTest::testFullApiAndReplay requires 404 for a complete PATCH to ID zero. |
| AI self-review | A response-loss fixture tied failure to first-ever creation of a label. Repeating tests against a persistent mock could skip failure injection | Scope the lost acknowledgement to one transport run. WorkflowsTest::testLostShippingResponse requires two calls and one shipment. |
| Automated style checks | Some argument spacing still differed after an initial formatter pass | Applied the formatter again and verified an uncached dry run. |
| Browser check | A one-result search displayed a plural label | Added singular formatting and checked JS syntax. |

Local tests include real MariaDB, real HTTP mock calls and separate process races. Browser checks used an IDE browser. Its phone preset cropped the desktop rendering, so a temporary 375-pixel frame was used to inspect the responsive dashboard. Temporary preview pages were removed. See [acceptance](ACCEPTANCE.md) for the limits of the evidence. No hosted CI result, external marketplace certification or production readiness is claimed.
