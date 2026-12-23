# HTTP API

[OpenAPI 3.1](openapi.yaml) describes 32 operations under `/api/v1`. Clients use a bearer token. Session endpoints under `/ui` are reserved for the browser. Use JSON objects for mutations, including `{}` for transitions. Upload files as multipart form data. JSON bodies have a 1 MiB application limit.

```sh
BASE=http://localhost:8187/api/v1
TOKEN=$(docker compose exec -T app php bin/console token)
curl -sS -H "Authorization: Bearer $TOKEN" "$BASE/products?q=router&active=1&sort=price&dir=asc"
curl -sS -H "Authorization: Bearer $TOKEN" "$BASE/inventory?warehouse=Portland"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: receive-demo-01' -d '{"product_id":1,"warehouse_id":1,"quantity":5,"reason":"Demo receipt"}' "$BASE/inventory/receive"

# Repeat this block with the same token and key to retrieve the saved order.
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: channel-demo-01' -d '{"warehouse_id":1,"account_id":1,"external_id":"DOC-101","customer":"Example","reserve":true,"items":[{"product_id":1,"quantity":2}]}' "$BASE/orders"

curl -sS -H "Authorization: Bearer $TOKEN" -F dry_run=1 -F file=@tests/Fixtures/mixed.csv "$BASE/imports"
```

Use the returned order ID in place of 121 for a newly reserved order.

```sh
ID=121
for action in confirm ship deliver return
do
  curl -sS -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
    -H "Idempotency-Key: order-$ID-$action" -d '{}' "$BASE/orders/$ID/$action"
done
```

Admin and manager can write. Job retries require admin. Read access includes the audit log and costs. `php bin/console token 3` issues a viewer token inside the container. The default user ID is 1.

## Resource behavior

Successful responses contain `data` and `request_id`. Lists have `data.rows`, `data.page`, `data.total` and `data.sorts`. Choose a returned sort field. Page is one-based. Limit defaults to 15. Values outside 1–100, page numbers outside 1–1,000,000 and directions other than asc or desc return 422. Direction defaults to descending. Use `q` for substring search. SQL wildcard characters are supported. Filters are exact. The exceptional `products?sku=NET-0001` returns one product. Product `grade` means condition. Supply money as decimal strings, for example `"19.90"`. Send `{"active":0}` with PATCH to deactivate.

For inventory moves omit `reason` or supply a string of up to 255 characters. Explicit null returns 422. `inventory/adjust` takes a signed delta. Transfer requires destination warehouse ID. Orders default to pending. Send `items` as a JSON array of 1–100 line objects. A JSON object with keys such as `"0"` and `"1"` returns 422 with field `items`, even when the same key previously succeeded with a valid array. The rejected request neither writes stock nor consumes the key. For direct orders omit both marketplace fields. For marketplace orders supply an integer `account_id` and a nonempty string `external_id` together. Explicit null identifiers return 422. The create response includes price snapshots. Sync and stock enqueue a job and return its ID. Poll jobs and sync for outcomes. Supplying the dry_run form field enables validation regardless of value. Omit it to apply. Download errors from `imports/{id}/errors` as CSV.

### Editing products

Product reads and new successful writes include an integer `version`. Send only the fields you changed. Include the version you read as `expected_version`, for example `{"price":"19.99","expected_version":1}`. A conflict returns 409 with field `expected_version`. Read the current product and review the conflicting changes before trying again. The browser retries once when the fields being edited are unchanged. For compatibility, a PATCH without the version is unconditional. Every newly committed edit increments the version.

If a response is lost, retry with the same key and the exact last payload, including the last `expected_version`. The open edit dialog retains this pair even after merging independent changes. Changing an input starts a new request. After a reload or a closed dialog, read the product again before deciding whether to submit another edit.

A replay of POST or PATCH stored before migration 002 can still return the original product without `version` (OpenAPI `LegacyProductReplay`). Do not infer a version from that snapshot. GET `/products/{id}` before the next edit and use its current version. Keep existing keys through the upgrade. Scheduled cleanup removes old records in bounded batches, so the transition has no fixed cutoff.

PATCH requires at least one editable property. An empty body object, a version alone or an unknown property returns 422. Order and inventory JSON requests require integer IDs and quantities. Clients previously sending numeric strings must send JSON numbers. Browser form values are handled separately.

## Filtered views and response contracts

- `GET /products?scope=low` includes active products with fewer than ten units available across warehouses, including products without a balance. `GET /jobs?scope=sync&status=failed` selects failed stock pushes and order pulls. These views back the corresponding dashboard links.
- `GET /jobs` omits worker ownership and schedule keys. `GET /imports` omits internal storage filenames. A missing error-report batch returns a JSON 404. A real batch with no errors returns CSV headers.
- Use canonical decimal resource IDs without leading zeroes. For marketplace ingestion keep the spelling of the external ID stable. A case-insensitive database match with a differently spelled external ID is rejected as a conflict.
- `GET /me` returns a numeric token record ID, never the secret. Every successful JSON operation has a typed data schema. The API contract test checks the request and response against [OpenAPI](openapi.yaml), including multipart CSV upload, report content and X-Request-ID. Invalid request cases validate their error responses separately.

## Retry contract

All JSON POST and PATCH operations require `Idempotency-Key` with 1–100 letters, digits, colons, dots, underscores or dashes. Invalid keys return 400 before requesting a shipping label. Scope is token ID or session user ID plus method and path. Fingerprints cover the decoded payload, normalizing map ordering and preserving list order. Replaying a committed request returns its original data and success code with a new correlation ID. Concurrent callers wait on the unique key. Rollback allows a retry. A different payload against a committed key returns 409. Cron deletes up to 500 records older than 24 hours each minute. After eviction a key may be treated as new. Keep the external order ID stable across tokens and retries. A repeated multipart upload creates a separate batch.

A new key for the same marketplace sale uses the current order state. If the customer, warehouse, reference and lines match, `reserve=true` reserves an existing pending order. A shortage returns 409 and leaves the order pending. A later state is returned unchanged. Reusing an earlier committed request key still returns its original snapshot. Use GET to see the latest state.

| Code | Meaning |
|---|---|
| 200 | Read, transition, queued sync, stock change or patch |
| 201 | Product, order or batch submission accepted, including order replays |
| 400 | Malformed JSON object or missing/invalid key |
| 401 | Missing or invalid credentials |
| 403 | Role denied or invalid browser CSRF token |
| 404 | Unknown resource or operation |
| 405 | Unsupported HTTP method |
| 409 | Duplicate SKU, key or order conflict, insufficient units, invalid transition or expired hold |
| 413 | JSON over limit |
| 415 | Expected JSON or multipart form content type |
| 422 | Field validation, invalid sort, missing reference or rejected upload |
| 429 | Browser login throttled |
| 500 | Unexpected failure or file storage error |
| 502 | Malformed provider response |
| 503 | Provider unavailable or transaction retries exhausted |

Errors use `{"error":{"message":"Insufficient stock","field":"request"},"request_id":"…"}`. X-Request-ID repeats the correlation identifier. Web server rejections before PHP may differ.
