# Business rules

SKU is unique. Deactivate products to keep references intact. A new order accepts active products only, 1–100 distinct lines and 1–99,999 units per line. A pending order can still reserve a previously selected product. The internal number is SB- followed by the order primary key. A null marketplace denotes Direct. A marketplace requires both account and external ID. Prices are USD strings with up to two decimal places. MariaDB multiplies exact DECIMAL snapshots by integer units. Total excludes tax and freight.

A paid marketplace pull can reserve a matching pending order. The order keeps its original prices. A rejected reservation leaves a previously pending order pending. Repeated imports preserve later states including cancellation, expiry and return.

| From | Action | To | Physical change | Held change |
|---|---|---|---|---|
| New | Create | pending | 0 | 0 |
| pending | reserve | reserved | 0 | +q |
| reserved | confirm | confirmed | 0 | 0 |
| pending | cancel | cancelled | 0 | 0 |
| reserved, confirmed | cancel | cancelled | 0 | −q |
| reserved, confirmed | expire when due | expired | 0 | −q |
| confirmed | ship | shipped | −q | −q |
| shipped | deliver | delivered | 0 | 0 |
| delivered | return | returned | +q | 0 |

Every other transition is rejected. Create with `reserve=true` includes reservation in one transaction. Reservations last 30 minutes in UTC. Confirmation keeps the original deadline. At the deadline confirmation and shipping are blocked even if cron is delayed. Cancellation may release a due hold before the expiry worker reaches it. A delivered order can be returned in full once. Shipment tracking stays in history.

On hand must cover reserved units. Available is their difference. Receiving accepts positive deltas. Adjustment accepts a signed nonzero delta. Transfer debits one warehouse and credits another with a shared reference. Held units cannot be moved. A balance is created on its first posting. Reconciliation compares both ledger sums and active reservation quantities against balances in one SQL statement.

Dashboard valuation is purchase cost times physical units including reservations. Low stock means fewer than ten available across all warehouses for an active product, including products without balances. The chart sums positive and negative physical postings on days with movements over 14 UTC dates. Transfers count on both sides.

## CSV

Use Imports → Upload CSV. The first row must match `sku,name,manufacturer,model,category,grade,description,cost,price` in order. UTF-8 with optional BOM, double-quoted fields and comma, semicolon or pipe separators are supported. Use New, Refurbished or Used. Files are limited to 25,000,000 bytes. [Examples](../tests/Fixtures) include valid, duplicate, invalid and mixed input.

Imports create products only. Dry run validates and records batch metadata without inserting products. The parser streams logical records and ignores blank rows. Error numbers count CSV records including the header and blank rows. Validated SKUs are tracked in the database, including within a dry run. The first valid occurrence wins. A chunk of 200 records commits accepted rows, rejected row messages and a restart checkpoint together. Unexpected errors roll back that chunk. A retry reads from the beginning and skips committed records. Earlier chunks survive. Download Error CSV for row numbers and safe validation messages. Formula-like message prefixes are escaped.
