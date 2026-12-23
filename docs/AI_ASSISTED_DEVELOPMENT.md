# AI-assisted development record

The owner specified the business domain, plain PHP stack, local-only integrations, testing objectives, UI direction and documentation requirements. AI generated the implementation, migration, Compose configuration, tests, fictional fixtures, interface and documentation. AI also ran local checks and performed self-review. The owner manually compared all three accounts and reported that the admin screens looked the same. This was functional feedback. The record contains no independent code review or release approval.

AI proposed the modular monolith boundaries, single-role user model, integer units, USD DECIMAL snapshots, deterministic balance ordering, READ COMMITTED, transactional replay records, advisory migration lock, expiring job leases and 200-record CSV checkpoints. The assumptions include one warehouse per order, full returns, a 30-minute reservation and a provider capable of returning the same label for an order reference.

## Pre-publication review

AI reviewed the HTTP input contract and reproduced a direct order being reserved when the caller sent an explicit null external ID. The regression first observed HTTP 201 instead of 422. The fix checks supplied fields before the service can commit a write. Functional and contract tests cover the identifier pair and the optional stock reason, including a valid follow-up with the same key.

A checkout in a private temporary directory allowed the root CLI to complete setup while Apache returned 403. The Apache log identified missing traversal permissions. Setup now probes the HTTP endpoint and reports a failed check. The documentation explains the bind mount requirement. The application image tag is scoped to the Compose project to keep independent builds separate.

## Request and replay follow-up

AI reproduced an order created from a JSON object and a failed retry after merging edits from two tabs. The changes preserve the order container type through validation, retain the last attempted product edit and document saved responses across schema upgrades. Local checks included the previous writer on schema 001 and the current writer on 002. Browser tests simulate delayed reads and loss of a successful reply.

## Regression work after the audit

AI reproduced a paid pull leaving a pending order unreserved, then changed the existing-order path and added regression tests. Additional checks exercised local commits before provider rejection, concurrent edits, lease takeover and a real database timeout during CSV import. See the [local verification record](ACCEPTANCE.md) for the tested scope. Human approval has not been recorded.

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

## Second pre-publication review

The owner requested a second review covering the UI and OpenAPI. AI inspected the code, implemented fixes and ran the new checks locally. No independent human sign-off is implied.

| Finding | Correction and evidence |
|---|---|
| Dashboard links selected warehouse rows or unrelated job types. | Added matching low-stock and sync scopes. ApiTest compares filtered totals with dashboard metrics. Chromium exercised both links. |
| Listing queries included worker ownership and internal import filenames. | Explicit projections and typed resource schemas protect these boundaries. The HTTP suite checks private columns. |
| An exhausted lease could strand an import in processing. | The queue updates both states together. WorkflowsTest drives terminal lease expiry, manual recovery and successful completion. |
| A success status with a negative marketplace acknowledgement was counted as a successful push. Malformed JSON objects could resemble empty pages. | Added response shape and acknowledgement checks, a declining mock mode and regression tests for both paths. |
| The initial contract described many response bodies as arbitrary data. The validator also surfaced an inconsistent binary CSV declaration. | Defined typed responses, UTF-8 CSV media handling, required correlation IDs and real Apache examples for every documented operation. |
| The first browser test targeted the list filter instead of the edit dialog because both expose an active field. | Scoped test selectors to the open dialog and verified deactivation and reactivation against visible rows. |

## Role visibility follow-up

The owner reported that the three accounts looked alike. AI review found shared navigation and a role cached in each tab. The existing policy permits all roles to read the same records. The update explains permissions, refreshes other tabs on session changes and explicitly allows only known write roles. Functional tests check permission errors with valid CSRF tokens. During the browser run a status message intercepted a dashboard link, so the noninteractive message now ignores pointer events.

The new two-tab test initially timed out during viewer sign-in. Logout now rotates the session and creates a shared anonymous CSRF token before tabs reload. Both the focused browser scenario and the full acceptance run passed.
