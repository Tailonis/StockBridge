# Database

[Base schema](../database/migrations/001_core.sql) · [Product version](../database/migrations/002_product_version.sql) · [Plans](PERFORMANCE.md)

MariaDB uses InnoDB and utf8mb4. Connections set UTC and READ COMMITTED. All stock amounts are whole units. Product cost and price are DECIMAL(11,2). Up to 100 items of 99,999 units fit the DECIMAL(18,2) total. The single permitted currency is USD. Product category is a label without independent metadata. Roles are mutually exclusive. There are 19 business and infrastructure tables plus schema_migrations.

```mermaid
erDiagram
  users ||..o{ api_tokens : owns
  products ||--o{ inventory_balances : stocked
  warehouses ||--o{ inventory_balances : stores
  inventory_balances ||..o{ inventory_movements : explains
  warehouses ||..o{ orders : fills
  marketplace_accounts |o..o{ orders : originates
  marketplace_accounts ||..o{ marketplace_sync_runs : records
  orders ||--|{ order_items : includes
  products ||--o{ order_items : identifies
  order_items ||--o| stock_reservations : reserves
  orders ||--o| shipments : dispatches
  import_batches ||..o{ import_errors : rejects
  import_batches ||--o{ import_rows : deduplicates
  inventory_balances {
    int product_id PK,FK
    int warehouse_id PK,FK
    int on_hand
    int reserved
  }
  order_items {
    int order_id PK,FK
    int product_id PK,FK
    int quantity
    decimal price
  }
  orders {
    int id PK
    int warehouse_id FK
    int account_id FK
    string external_id
    decimal total
    datetime expires_at
  }
```

Solid lines indicate that the parent key participates in the child primary key. Dotted lines use a separate child identity. The application enforces the minimum of one item per order during creation. A foreign key alone cannot enforce this minimum.

Standalone tables are attempts, audit_logs, jobs, idempotency_keys and schema_migrations. Audit and movement actors are immutable text snapshots, including system actions. Job arguments and audit references have different domains per action. The application validates their targets. A direct order has null account and external ID. A deadline is present only during an active hold in normal service use. A nullable job owner denotes an unclaimed lease. A nullable response exists only during key processing.

## Access paths and constraints

- Product SKU uniqueness prevents concurrent duplicates. Active/category/id supports filtered listings. Name supports ordering. Substring queries can scan.
- The balance primary key is product and warehouse. The reverse index supports warehouse access. A composite foreign key ties every movement to its balance. Update and delete triggers reject ledger edits. Balance checks enforce nonnegative physical and reserved values.
- Order items use order and product as primary key. Reservations reference that composite key, deriving quantity from immutable lines. Status and deadline drive expiry. Status and ID support filtered lists. The unique account and external identifier pair deduplicates provider orders.
- Shipment order primary key and unique tracking constrain duplicate fulfillment. Job status/due/id narrows claims. Unique schedule keys suppress duplicate cron buckets. Import rows use batch and SKU. Errors use batch and record number.
- Idempotency keys use binary collation and a primary key of client, operation and key. Creation time supports incremental cleanup.

## Product edits

Migration 002 adds an unsigned version counter starting at 1 for existing and new products. Run migrations before switching writers. Catalog compares an optional expected version while holding the product lock, then increments the counter with the update. Old writers ignore the column and cannot participate in conflict detection. Stop them before relying on version checks. During application rollback leave the additive column in place and refresh all open edit forms before upgrading again.

## Migration and rollback

Run `make migrate`. Zero-padded SQL filenames sort lexically. Db::migrate acquires a connection-scoped MariaDB advisory lock, creates the tracking table if necessary and records each version after its last statement. It reports the version and failed statement index. Use simple SQL statements separated by semicolons. Avoid embedded semicolons and custom delimiters. Do not edit versions already applied to shared environments.

DDL implicitly commits. A failed version may leave some objects in place without a tracking row. Stop writers, inspect the failing version and SHOW CREATE TABLE, and compare with a verified pre-change backup. Restore the backup or reverse only the confirmed partial DDL under review before rerunning. Prefer additive changes, deploy compatible readers and writers, backfill and remove obsolete columns in a later release. Revert application code while old columns remain available. No automatic down migrations or development reset run at startup.
