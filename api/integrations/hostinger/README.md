# Hostinger catalog sync — dry-run only

**Current safety override:** `hsOutbound()` now refuses every `dry_run:false` request with `enabled:false`, `hostinger_live_writes_disabled` and zero remote requests, before reading configuration or accessing SQL. The older live test instructions below are historical and MUST NOT be executed. The webhook still fails closed. See [MULTI_SOURCE.md](MULTI_SOURCE.md) for the multi-source implementation, exact function/file inventory, proposed schema, tests and blockers.

## Routes

- Public receiver: `https://api.example.com/v1/webhooks/hostinger`
- Authenticated outbound: `POST https://api.example.com/v1/sync/hostinger/units/{numeric_inventory_id}`
- Outbound uses the existing API/MCP bearer authentication. It does not use the Hostinger key as caller authentication.

## Configuration (server environment only)

- `HOSTINGER_ECOMMERCE_API_KEY`: store-scoped management key accepted by Hostinger's `/platform/v1` API; this is not a cart token or necessarily the account-wide hPanel API token.
- `HOSTINGER_ECOMMERCE_STORE_ID`: `store_…` ID belonging to that key.
- `HOSTINGER_ECOMMERCE_SALES_CHANNEL_ID`: `scha_…` channel belonging to that store.
- `HOSTINGER_ECOMMERCE_WEBHOOK_SECRET`: signing secret returned once by webhook registration. Receiver remains fail-closed even when set until the official delivery signature/envelope contract is supplied.

No store/channel IDs or management key were found in this deployment. Shell variables do not automatically configure PHP-FPM; set these in the hosting environment available to web PHP, not in a public file. Do not send secrets through chat or MCP events.

## What is implemented

The existing PHP `v1.php` router loads the isolated integration only on the new routes. Existing routes, inventory tables, media serving, storefront and MCP code remain unchanged.

Outbound supports single-variant physical products: create, update name/description/status and the matching variant's SKU, price and inventory, delete the mapped product, and attach existing inventory public image URLs using the documented image import endpoint. Create requires an active unit and a strictly positive minor-unit price; Hostinger creates it published immediately. Update may hide non-active units as draft. No currency decimal assumption is made. Existing remote sale prices and unrelated variants, collections, SEO and gallery entries are not replaced. Multi-variant or unexpected currency/type shapes are rejected. Images are append-only, not removed from the official gallery. No inventory fields are modified by outbound operations. Channel IDs scope local mappings; verify channel visibility in Hostinger separately, because these management operations are store-scoped.

A DB advisory lock serializes operations on a store/unit. Durable operation keys make completed duplicate requests return their prior result and conflicting key use return 409. Remote mutations are never automatically retried. A partial/lost remote answer leaves an `uncertain` operation and mapping; repeat/new keys cannot recreate or resync it without reconciliation. Returned product IDs and each successfully imported image are saved before further writes. This is deliberately conservative: a timeout could mean the remote write succeeded.

## Inbound blocker — do not register as production-ready

The official public store-key schema documents webhook registration and the three product event names, but contains no delivery envelope, signature header, signing algorithm/preimage, encoding, delivery identifier or timestamp rules. Do not infer these from Stripe or other providers. The receiver currently accepts POST without the API bearer, limits request size, and returns 503 without logging/storing/processing the body. GET returns 405. It does **not yet verify signatures, deduplicate webhook deliveries or upsert/delete inventory units/media**. Supply the official delivery specification and a redacted representative delivery before completing inbound. A signing secret alone is insufficient.

Pending inbound design: verify exact raw bytes and official timestamp/signatures before decoding; validate store/channel and full event payload; atomically deduplicate authenticated delivery IDs with payload hashes; serialize product changes; track remote revisions/tombstones; map only stable IDs (never titles/SKUs); create source-owned inventory rows supplying the existing required eBay JSON columns; change/delete only Hostinger-owned fields/media and preserve orders and all unrelated records. Do not hard-delete shared local units on remote deletion. No speculative inbound data mapping is installed.

## Database migration

`001_sync_state.sql` was applied with `php integrations/hostinger/migrate.php`. It is additive and safe to rerun:

1. `hostinger_catalog_links`: stable store/channel/unit and remote product/variant identity, ownership, sync status, imported image URL ledger and timestamps. Unique store/channel/unit and store/product keys.
2. `hostinger_sync_operations`: direction + unique request/delivery key, payload hash, unit ID, status and result/plan.

No columns, indexes or data were changed in existing tables. No foreign keys were added to existing tables. Migration never executes on web requests; the integration folder refuses public HTTP access. Do not drop state tables after real remote sync: losing mappings/idempotency history can create duplicate remote products. Currently both tables are empty. To undo before real sync, remove the two router branches and drop only these two new empty tables.

## Dry-run and test procedure

1. Configure store and channel IDs in server environment. API key is not needed for a dry run. Check existing authenticated `/v1/health`, `/v1/units`, and unauthenticated `/v1/public/catalog` first.
2. Pick an active inventory numeric `id` with title <=255 characters, description <=5000, non-null currency, minor-unit price and quantity. Verify its media URLs are publicly reachable images. Run:

   ```sh
   curl --fail-with-body -X POST \
     'https://api.example.com/v1/sync/hostinger/units/UNIT_ID' \
     -H "Authorization: Bearer $SMART_API_TOKEN" \
     -H 'Content-Type: application/json' \
     --data '{"action":"create","dry_run":true}'
   ```

   `SMART_API_TOKEN` above is a caller shell placeholder for the existing API bearer; it is not a new server setting. Review `plan`; dry run defaults to true, writes no DB state and makes no remote calls. Update/delete dry runs require an existing mapping.
3. In an owner-approved test store with a working store-scoped key, send the same route with `{"action":"create","dry_run":false,"idempotency_key":"test-create-UNIQUE-001"}`. This really publishes a physical product. Verify official product identity, stock, price, images and channel visibility. Repeat the exact request/key: it must return `duplicate:true` and no additional remote requests. Reuse the key with `action:update`: expect 409.
4. Change only the approved unit's intended fields, run update dry run, then `{"action":"update","dry_run":false,"idempotency_key":"test-update-UNIQUE-001"}`. Confirm unrelated official fields and existing gallery entries remain. A second update does not re-import previously successful source image URLs.
5. Test delete dry run and then, only for the test product, `{"action":"delete","dry_run":false,"confirm_delete":true,"idempotency_key":"test-delete-UNIQUE-001"}`. Local inventory/media are retained; the remote mapping becomes deleted.
6. A failed/ambiguous write returns a sanitized error. Inspect operation plan and mapping in MySQL and reconcile in the official shop before changing `uncertain` state. Never simply retry creation with a new key. If a response was lost, manually attach the verified remote product/variant IDs to the exact unit's mapping; record verified successful image imports. Review failed operation status and set mapping `synced` only after proving remote state. Keep failed operation keys as uncertain; use a fresh key for a reviewed subsequent update. These recovery edits require operator review; no automatic recovery endpoint is exposed.
7. Webhook route checks now: unsigned POST returns 503, GET 405, >1 MiB returns 413. No inventory writes occur. Do not run a live webhook acceptance test until the missing contract is implemented. Then test valid/tampered raw body, wrong signature/secret/store/channel, duplicate delivery, same ID with changed body, concurrent duplicates, rollback/retry, update-before-create and deletion tombstones, and confirm unrelated data is unchanged.

## Authoritative references used

- https://api-ecommerce.hostinger.com/v2/llms.txt
- https://api-ecommerce.hostinger.com/v2/llms/ecommerce.md
- https://api-ecommerce.hostinger.com/v2/store-key-docs.json

No production shop writes or signed inbound end-to-end tests were performed: credentials/store/channel IDs and webhook delivery specification are missing.
