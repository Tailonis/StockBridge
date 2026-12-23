# Architecture and operations

```mermaid
flowchart LR
  Browser -->|session and CSRF| HTTP
  Client -->|bearer| HTTP
  HTTP[Apache public/index.php] --> Controller
  Controller --> Application
  Controller --> Reports
  CLI[bin/console] --> Application
  Cron --> CLI
  Worker --> CLI
  Application --> Domain
  Application --> Db
  Reports --> Db
  Db --> MariaDB
  Application --> Adapters
  Adapters --> Mock[Local HTTP providers]
```

The front controller establishes the request ID, authentication boundary and exception mapping. Controller dispatches to application services. Reports owns read queries. Db owns prepared execution, nested transaction participation, retries and advisory locks. Mutation SQL lives next to the relevant business rule. Input and Lifecycle hold pure rules. The static HTML shell loads self-hosted CSS and JS. The browser uses the same operations as API clients through a separate session path.

## Reservation protocol

1. A critical HTTP write inserts or locks a unique key inside the transaction. An uncommitted insert represents work in progress. A competing connection waits for commit or rollback.
2. External order creation uses the unique account/reference pair and LAST_INSERT_ID to resolve races. Existing items and customer/warehouse must match. New lines store current USD prices under shared locks.
3. Lock the order header. Walk products in ascending numeric order. A transfer visits warehouses in ascending order. Upsert the balance to handle a missing row, then read it FOR UPDATE.
4. Post deltas and audit in the same transaction as reservation state. Confirm and ship recheck the database deadline after potentially blocking writes. A rejected transition rolls back all lines.
5. Save the response before commit. Serve it on retries. A failure before commit leaves the key free. Each delivery has a distinct correlation ID.

READ COMMITTED reduces range contention. Existing balance rows serialize writers. Unique checks, foreign keys and overlapping writes can still deadlock. The outer transaction retries error 1213 or 1205 twice with 10–50 ms jitter and a four-second session lock timeout. Nested calls join the same transaction. They have no independent savepoint. A transient error propagates to the owner. Business conflicts are terminal for that invocation.

## External boundaries

The adapter maps provider-specific pages and paid states to order references, SKUs and counts. Pull commits each order independently. A rejected item marks a run partial if another succeeded. Repeating a pull reuses the order. A matching pending sale is reserved under the order lock when the incoming event requests stock. A terminal order stays closed. Sync history counts locally resolved orders (including repeats), those currently reserved, local rejections, successful status acknowledgements and failed acknowledgements. The first three failures contribute a bounded sample of stage, sanitized reference and reason. A run can fail with local reservations already committed. Check the referenced orders before retrying. Stock pushes send absolute availability for listed SKUs in warehouse 1. Order acknowledgements use local status. Marketplace calls and label requests run outside database transactions. Transport uses a 500 ms connect timeout, a 2 s total timeout per attempt, three attempts for transport errors or 429/500/503, exponential pauses and Retry-After. Delays above five seconds end the interactive attempt. A worker can reschedule the operation. Invalid JSON, malformed provider pages, unsupported tracking states and explicit negative acknowledgements are rejected. A 200 with a rejected inventory update fails the sync run.

For a future Shopify, Amazon or eBay adapter implement MarketplaceClient, register it in Sync, persist account-specific listing mappings and cursors, provide secure credential storage, verify webhook signatures and add contract tests against authorized sandboxes. Revisit allocations and provider-specific quotas before enabling writes.

Shipping preflights the deadline and requests a deterministic provider label keyed by environment and order. The mock persists a tracking number before simulating response loss. Retries retrieve the same number. The local transition then locks and validates the order, inserts one shipment and fulfills its reservations. Concurrent cancellation or expiry can leave an unused provider label. A real carrier would need a durable intent, lookup and void workflow.

## Jobs and recovery

Cron invokes `schedule` once per minute. A unique type, argument and time bucket deduplicates each scheduled enqueue. Expiry runs every minute, tracking every five, stock every ten, order pulls every thirty and reconciliation hourly. The first tick in a bucket schedules work. Expiry scans up to 500 eligible orders per invocation.

Workers select one due job FOR UPDATE SKIP LOCKED. They commit a random owner and a five-minute lease before executing the handler. Only the current owner can finish the row. A stale worker records `lease_lost` when its conditional update changes zero rows. Its handler may already have performed work. Failure schedules a retry after 10 or 100 seconds. After three claims an exhausted job fails. The final lease sweep updates an unfinished CSV batch together with its job. A manual retry restores the failed batch to pending in the same transaction as the job and audit event. A completed batch stays completed. An abandoned lease becomes eligible again. Concurrent handlers are possible if a task outlives its lease. No exactly-once guarantee is implied.

Inspect Background Jobs and Sync history. Check `docker compose logs worker`. Restore an unavailable provider, file or database, then use Retry as admin or `docker compose exec -T app php bin/console jobs:retry ID`. Inspect and reconcile ambiguous provider effects first. For a single claim run `php bin/console jobs:work --once` in the app container. Restart a crashed worker with `docker compose restart worker`. Restart long-running workers after PHP edits. Reconciliation only reports drift. Investigate the ledger and reservation state before any separately authorized audited correction.
