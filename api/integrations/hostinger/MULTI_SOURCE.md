# Multi-source catalog ingestion — implementation and handoff

## Status and scope

Safe planning/test slice implemented. **Not an end-to-end production import.** No automatic imports, persistence, Discord messages, webhook registration, publication, deletion, marketplace requests or cross-marketplace writes were enabled. No schema/data migration was applied. All additions remain under the integration's existing `Require all denied` rule; no new API route or daemon exists.

The only behavior change to an existing route is intentional: `catalog.php::hsOutbound()` refuses `dry_run:false` even with credentials configured. Existing live implementation is retained behind this unconditional gate, not re-enabled by an environment flag. Existing dry-run planning and webhook fail-closed behavior remain.

## Production inspection and reuse

Inspected `v1.php` (`insertBatch`, `allowed`, `mediaRows`, snapshot import, unit patch, review_alerts/sync_events import), `mcp/index.php`, `mcp/index.js`, `mcp/schema.sql`, existing integration files, deployed MySQL column/index definitions, and MCP event types. Searched the available deployment for Discord/import/reconciliation handlers. No production Discord bot approval handler, eBay listing discovery worker, or sale/quantity reconciler is deployed here. The eBay PHP files are deletion notifications, not catalog reconciliation. MCP is an agent coordination bridge, not a staff approval system. Historical migration events are not an authenticated approval contract.

The new code reuses `hsQuery`, `hsPublicImage`, existing inventory/media row shapes and review_alerts payload format. Existing `hostinger_catalog_links` is consulted for stable product/variant mappings, only trusting completed outbound mappings with a sync timestamp and an existing inventory row. Legacy eBay item IDs/source-item IDs are discovered as **unverified blockers**, not guessed account-scoped mappings. Neither title nor SKU is an identity key. Existing `hostinger_sync_operations` is the designated future idempotency ledger; it is not modified or written now.

Do NOT call `insertBatch` to apply these plans: its duplicate inventory upsert overwrites fields without revision/approval checks. No parallel quantity engine or Discord workflow was built to bypass the missing production code.

Discord-originated inventory stays in the existing workflow and existing inventory records. It can be linked through explicit verified identity proof, just like any existing unit; its quantity and canonical fields are never seeded again from a marketplace snapshot.

## Exact changed/new files and functions

- **Changed:** `catalog.php`: `hsOutbound` unconditional live-write gate; no other existing functions changed.
- **Changed:** `README.md`: current safety override and handoff link.
- **New:** `ingestion.php`:
  - `hsCanonical`, `hsDigest`: deterministic sorted-object hashes; array order retained.
  - `hsIdentity`: case-sensitive source + verified seller/store scope + listing/product ID + variant identity. eBay offer-only objects are blocked (manual listings need listing IDs).
  - `hsSnapshot`: normalized snapshot validation and lossless retention of IDs, SKU, price, quantity, photos, source, raw payload and attributes; requires remote/observation timestamps.
  - `hsDiscover`: bounded, cursor-paged **injected read-only adapter** interface; validates scope, deduplicates exact repeats, blocks inconsistent snapshots/cursor loops. No built-in live provider reader.
  - `hsMatch`: verified stable mapping lookup, variant/identity collision handling. No title/SKU match.
  - `hsExistingMappings`: read-only queries of existing Hostinger links and eBay inventory IDs; never treats unverified legacy matches as unmatched.
  - `hsCandidatePlan`: candidate and existing `review_alerts` payload proposal, exact-repeat/stale protection, approval invalidation on edits; Discord dispatch explicitly blocked.
  - `hsFieldPolicy`: explicit field ownership policy.
  - `hsApprovalPlan`: original-only/both/hold/reject outcomes, reviewed-hash checks, verified existing-unit link or create-once row/media plan. No execution.
  - `hsReconcilePlan`: revision/manual-edit/echo detection; authoritative quantity-only channel target proposals for the **existing reconciler**; no execution or independent decrement logic.
- **New:** `ingestion-dry-run.php`: CLI-only JSON fixture/export planner; no provider or SQL calls.
- **New:** `002_ingestion_review.sql`: unapplied review-only additive migration.
- **New:** `tests/ingestion-test.php`: executable dependency-free safety tests.
- **New:** this `MULTI_SOURCE.md` handoff.

## Snapshot/adapter contract

Normalized snapshots include `source` (`ebay` or `hostinger`), `scope` (authenticated seller identity/store ID), `ids` (`product_id`, `listing_id`, `offer_id`, `variant_id` as applicable), `sku`, `title`, optional `description_html`, integer `price_minor`, ISO currency, integer nonnegative `quantity`, `manage_inventory` (true if supplied), `photos`, `attributes`, full `raw`, trusted RFC3339 `remote_updated_at` and `observed_at`.

The eBay reader must cover **Trading/manual listings as well as Sell Inventory offers**. No SKU-based fallback or invented offer ID for Trading listings. Hostinger reader must enumerate products and flatten each variant separately, not sum quantities. Distinct accounts/variants have distinct candidate keys. A missing variant identity on a variant-bearing product must be rejected by the authenticated adapter; the generic planner cannot infer provider topology. Unmanaged inventory, missing trustworthy revisions and partial snapshots require review rather than automatic import. Photos are preserved losslessly; only safe HTTPS URLs are proposed as inventory_media, without downloading or claiming MIME/content hashes. URL hashes deduplicate references, not image bytes.

The adapter must attest account identity and obtain actual provider revisions, not substitute discovery time as the remote revision. The fixture runner's verified mappings are simulation assertions, not live authorization.

## Approval states and rules

Proposed candidate states: `pending_approval`, `held`, `rejected`, `approved_original`, `approved_both`, `applied`.

- `original_only` -> `approved_original`: preserve existing listing, no other-channel publication.
- `both` -> `approved_both`: staff authorization for both channels, **not permission to execute now**.
- `hold` -> `held`: no inventory/link/publication change; may review later.
- `reject` -> `rejected`: no inventory change and no remote deletion.
- `applied`: reserved for future successfully committed existing workflow; never emitted/applied by this implementation.

Pending/held can be reviewed. Review hash must match the latest candidate snapshot. Exact repeats are duplicates, equal/older changed revisions are blocked, newer edits to approved/rejected candidates become manual-edit review proposals (do not silently reopen). The persistence adapter must use candidate version/CAS and atomically audit reviewer, outcome, snapshot and Discord reference. A held/rejected listing stays on its original marketplace.

Approved new-unit plans initialize quantity exactly once and keep local status `review` until the actual existing workflow is wired; this prevents accidental storefront exposure. Link plans require explicit verified unit/identity proof, preserve existing quantity and write no canonical fields. A selected Discord unit is handled identically. Create plans supply required non-null eBay JSON columns even for Hostinger origin. Raw snapshots preserve every original ID/attribute/photo. Do not delete/recreate the origin listing.

## Field ownership and quantities

1. IDs/account/variant mappings are immutable and marketplace-owned; remapping requires verified staff review.
2. Origin marketplace seeds canonical title/description/SKU/price/currency/photos/attributes **only once for a new approved unit**. Once approved, MariaDB owns canonical fields. Remote manual edits are retained review proposals; never automatically overwrite newer DB fields.
3. Marketplace-only SEO, listing policies, sale settings and channel metadata remain marketplace-owned. Do not send full-product replacement payloads.
4. MariaDB owns quantity after approval. Linking another channel **never adds, sums or takes the maximum** of displayed stock. Missing/unknown DB quantities block planning. Manual increases require staff restock. Decreases go to the existing sale/order reconciler with authoritative evidence; do not decrement again based on a snapshot that may already reflect a processed sale.
5. Explicit staff outcome owns publication. Original-only must not create a second channel; reject is not deletion.
6. Trusted monotonic remote revision, reviewed snapshot hash, exact DB `updated_at`, verified mapping identity, and operation key are mandatory future execution preconditions. Same/older changed snapshots are conflicts. Own-write quantity hashes suppress echoes. Deduplicated target keys include unit, DB revision, channel identity and quantity; ambiguous writes must remain `uncertain`, using existing operation semantics.

Quantity targets are **not executable commands**: if a decrease/manual edit is pending, finish the existing order/manual reconciliation and regenerate targets from a fresh DB read. Never push the pre-reconciliation quantity back to a channel and artificially restore sold stock. Each write must fresh-read remote state and use provider conditional revision semantics (or block if unavailable); recheck DB revision immediately before dispatch. The planner only demonstrates these preconditions; it cannot guarantee concurrency with the external production worker.

## Proposed schema (not applied)

`002_ingestion_review.sql` adds only:

- `hostinger_import_candidates`: unique source/account/remote/variant identity and identity hash, original/latest snapshot, revision, approval state/outcome/reviewer/hash/version, existing inventory/review-alert/Discord references.
- `hostinger_verified_marketplace_mappings`: unique stable remote variant identity -> existing inventory unit; verification evidence/actor/time, original IDs/source, policy version, observation/revision, DB revision and last-write echo metadata. No separate inventory quantities (last-written quantity is transport metadata).
- `hostinger_import_observations`: unique candidate/hash immutable snapshots and decision audit payloads.

Reuse `hostinger_sync_operations` with direction `ingestion` for future transaction idempotency. Reuse `review_alerts` for the existing Discord handoff. No alterations to `inventory_units`, `inventory_media`, `hostinger_catalog_links`, or operations; `migrate.php` still loads **001 only**. Existing `UNIQUE(store_id,product_id)` cannot represent multiple inventory units per Hostinger product: preserve it, block live multivariant integration until the mapping/publisher design is reviewed. No automatic schema installer added.

## Checks and safe commands

```
php integrations/hostinger/tests/ingestion-test.php
find integrations/hostinger -name '*.php' -exec php -l {} \;
php integrations/hostinger/ingestion-dry-run.php /absolute/path/to/normalized-fixture.json
```

Fixture wrapper: `{"snapshot": <snapshot above>, "verified_mappings": [], "outcome": "both"}`. Optional `previous_candidate`, `reviewed_hash`, `unit`, `link_verification` simulate stale reviews and verified links. Keep real snapshots outside the public document root. Tests cover both origins, no title/SKU merge, account/variant separation, duplicate/ambiguous/unverified mappings, snapshot freshness, all approval outcomes, raw/media preservation, no stock increase when linking, manual increase/decrease handling, echo suppression, target deduplication, paging/loop detection, invalid quantities and unconditional create/update/delete live-write gates. 72 assertions pass without database/marketplace writes. PHP syntax checks pass. Schema reviewed against deployed column/index definitions but not applied or integration-tested. No browser-facing page changed.

## Remaining blockers — required before completion/enabling

- Actual production Discord intake/approval code, staff authorization/reviewer verification, callback payload/state and message-update contracts; consume review_alerts through that workflow, not MCP events or a replacement bot.
- Actual eBay importer/reconciler/publisher and order deduplication/revision contract. Verified seller-scope provenance for legacy inventory IDs and explicit staff-selected existing-unit mappings.
- Authenticated read-only provider adapters and representative redacted manual eBay (Trading and Inventory/variation) and Hostinger product/variant snapshots, verified pagination/revision semantics, store/channel config. No live discovery performed.
- Hostinger webhook official delivery signature/envelope contract remains unavailable; no registration or acceptance.
- Reviewed additive migration and transactional apply adapter using existing import services with locks/unique identities/CAS, immutable observation/decision audit and operations ledger. Rollback/concurrent approval/unknown remote outcome tests require the real services and an isolated test database/store.
- Existing quantity reconciler connection and provider optimistic concurrency protection for writes. Current DB timestamps have second precision; outside API PATCH/snapshot importer lack integration CAS guards. Do not claim stale-overwrite safety across those writers until the production contract handles them.
- Multi-variant Hostinger mapping compatibility and eBay account-scoped legacy collision verification. Live original-listing preservation/cross-listing cannot be verified without these adapters and an owner-approved isolated test environment.

Do not enable any automatic worker, publisher, webhook or deletion from this code. Completing the blockers must be a separately verified change; there is deliberately no enable flag here.
