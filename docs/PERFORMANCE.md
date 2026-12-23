# Query plans and measured work

Run `make explain` or pipe [database/explain.sql](../database/explain.sql) into the development MariaDB client. [Captured output](plans.txt) uses MariaDB 11.4.14 with 120 products, 360 balances, 124 orders and 26 jobs. EXPLAIN row counts are optimizer estimates. They are not elapsed times.

| Query | Observed access | Consequence |
|---|---|---|
| Substring product search with descending ID | PRIMARY index scan, Using where | LIMIT can stop early. A leading wildcard and multiple OR terms can scan the catalog. Exact SKU lookup uses uniqueness. Consider prefix search or full text for larger catalogs. |
| Single availability | const, PRIMARY, one row | Composite lookup matches the lock boundary. |
| Low stock | Product index scan, balance ref, temporary and filesort | Includes active products without balances. Aggregate all warehouses before limiting. Consider a maintained summary if reads dominate. |
| Recent orders | PRIMARY index and account eq_ref | A single joined page avoids per-order channel queries. |
| Expiry | Range on status and expires_at, index and filesort | The ordered ID batch needs sorting. Measure a deadline-first scan for large backlogs. |
| External lookup | const on account_id composite unique index | Provider references resolve to one order. |
| Claim | Range on status, index condition and filesort | Multiple eligible states require merging. Archive completed jobs and compare a due-first index at production cardinality. |

Listings fetch one bounded page plus a count. Stable IDs break ties. Offset pagination allows page jumps but deep pages are expensive and concurrent changes can shift results. Seek by sort field and ID for long histories. Order detail reads header and lines separately. Write paths intentionally issue per-item locking statements in deterministic order. Reports aggregate or join in SQL. Exact dashboard counts and full reconciliation may need scheduled snapshots as history grows.

## CSV observation

`make benchmark` generates a temporary 100,000-row file and runs the dry-run importer on testdb. It requires a running stack with Composer dependencies. Keep tests and benchmarks sequential. To generate just the file run `docker compose exec -T app php bin/console csv:generate > var/products.csv` using a byte-preserving shell.

One local Linux Docker run on PHP 8.3.38 accepted **100,000**, rejected **0**, and measured **95.91 seconds** with **4,194,304 bytes** peak allocated PHP memory. The timer wraps processing after generation and registration, including validation, database duplicate detection and checkpoint writes. Memory uses memory_get_peak_usage(true) in the importing PHP process. MariaDB storage, generator memory, upload, network ingress and actual product inserts are excluded. This single dry run cannot predict deployment throughput. The importer still performs per-row SQL. Bulk staging is worth evaluating for high-volume imports.
