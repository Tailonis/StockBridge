# Manual verification plan

Allow about 15 minutes. Use fictional data. The steps below write to your local development database and leave an audit trail. To exercise a disposable database instead, run `make acceptance` after `make setup`. The automated suite resets only `stockbridge_test`.

## Start and sign in

From the project root run `make setup`, then `docker compose ps`. Expect healthy app, db, testdb and mock services, plus running worker and cron containers. Open [StockBridge](http://localhost:8187) and use the [local accounts](../README.md#run-locally). Begin as admin.

1. Try a wrong password once and then sign in. Expect an error followed by the Dashboard.
2. Open Low stock and Failed sync jobs. Compare the list totals with the dashboard counts. Clear each filter. Scheduled work can change counts between views.
3. In Products create a new SKU such as `QA-SW-01`. Use a new suffix on subsequent runs. Enter name **Lab switch**, manufacturer **Vela**, model **V24**, category **Network switches**, condition **New**, cost **40.00** and price **75.25**. Search for the SKU, deactivate it, find it in the inactive filter and reactivate it. A second creation with the same SKU must fail.

## Trace one product through the ledger

Use **Inventory → Move stock** for the first three rows. For orders select Portland, use the same SKU and write down each SB number. Check Inventory after every change. All three counts below are for Portland only.

| Action | On hand | Reserved | Available |
|---|---:|---:|---:|
| Receive 10 in Portland | 10 | 0 | 10 |
| Adjust by −2 | 8 | 0 | 8 |
| Transfer 3 to Denver | 5 | 0 | 5 |
| Create an order for 4 with Reserve now selected | 5 | 4 | 1 |
| Try another reservation for 4 and expect Insufficient stock | 5 | 4 | 1 |
| Cancel the first order | 5 | 0 | 5 |
| Create a new order for 2 with Reserve now cleared | 5 | 0 | 5 |
| Reserve and then confirm it | 5 | 2 | 3 |
| Ship it | 3 | 0 | 3 |
| Deliver it or wait for the tracking refresh | 3 | 0 | 3 |
| Return it | 5 | 0 | 5 |

Expect three units in Denver throughout the order steps. The second successful order should total **$150.50**. Change the catalog price and reopen the order to verify its original total. Confirm one shipment and one tracking number. In Movement log search for `order-<id>` using the numeric ID. Compare the events with Audit Log.

## Check integrations, imports and roles

- **Marketplaces** — Pull orders twice for DemoMarket. Check Sync history and Background Jobs after refreshing. Search Orders for `DM-4001` and expect one matching order, even if cron imported it earlier. Push stock for TradeHub and confirm completion.
- **Jobs** — If a seeded failed stock job is present, cancel the Retry confirmation first, then approve it. Refresh and verify completion. A previously retried job may already be completed.
- **Imports** — Upload [mixed.csv](../tests/Fixtures/mixed.csv) with Dry run selected. Refresh until completed. On a fresh catalog expect one accepted row and three rejected rows. Download Error CSV and check the reasons. Preview must leave the catalog unchanged. Applying the same file once creates `IM-01`. A subsequent preview should reject all four nonblank rows.
- **Permissions** — Sign out and sign in as manager. Verify product editing is available and job retry is absent. As viewer open product details and orders. Verify read-only fields, no stock mutation controls and no token generation.
- **API** — As admin use the [API examples](API.md) with one token. Repeat an order request with the same key and body. Compare the order ID and original response data. Change the quantity while keeping the key and expect HTTP 409. Keep tokens out of screenshots and commits.

## Finish

Run `docker compose exec -T app php bin/console inventory:reconcile`. Expect `[]` and exit code zero. If results differ, record the SKU, warehouse, order number, expected and actual balances and any request ID before changing data. Use [the automated scenarios](DEMO.md) for concurrency, expiry, provider failures and rollback.
