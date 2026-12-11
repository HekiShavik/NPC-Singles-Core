# NP Singles Core

Shared engine for NP Singles WooCommerce integrations.

## 0.4.0

Core now owns the shared AdminController and ProductImportService workflows in addition to the existing cache, HTTP, product index, inventory history and admin shell.

Game integrations remain responsible for their own API/data source, card normalization, finish rules, ProductBuilder, SKU conventions and game-specific UI details. Thin compatibility adapters keep the existing PSW/LSW class names stable while delegating to Core.

## 0.6.0
- Shared LocalCardIndex table for game-neutral local printing search.
- Generic LocalCardSearchController for game plugins.

## 0.7.0
- Offentligt game-agnostisk `CardCatalog` over den delte `LocalCardIndex`.
- `nps_core_get_card()` og `nps_core_search_cards()` til add-ons som Pricing.
- Struktureret opslag på stabile game/card-ID'er, navn, sæt og collector number.

## 0.7.1
- Singles-hubben husker senest valgte game_id pr. WordPress-bruger via user meta og bruger det som standard ved næste besøg.

## 0.8.2
- Tilføjer et batch-baseret efterbehandlingsværktøj under hvert spils Singles-indstillinger.
- Værktøjet anvender spillets aktuelle standardvægt på eksisterende Singles-produkter uden at ændre lager, pris eller status.
- Jobbet kan genoptages efter en netværksfejl ved at trykke på knappen igen, så længe standardvægten ikke er ændret.

## 0.8.13
- Fælles registry for eksterne datakilder på tværs af Singles-spil og pricing.
- Global `Datakilder`-fane i Singles med aktive providers, credentials og lokale daglige/månedlige requestbudgetter.
- Månedlige budgetter kan have egen nulstillingsdag; forbrug beregnes fra requesthistorik og kræver derfor ingen cron til nulstilling.
- Immutable raw provider-responses gemmes med checksum, tidspunkt, request og metadata, så normaliserede data senere kan spores tilbage til kilden.
- Fælles persistens til resumable syncjobs med cursor/checkpoint og statuser som fx `paused_quota`.
- Provider resources kan markeres `missing`, `incomplete` eller `complete`; komplette resources får ingen automatisk recheck-dato.
- Offentlige Core-funktioner til provider-registrering, credentials, quota-check, requestlog, raw storage, syncjobs og resource-state.

## 0.9.0-alpha.1 — condition foundation

- Shared `Condition` vocabulary: NM, EX, GD, LP, PL, PO (stored as lowercase term slugs in `pa_condition`, display name Stand).
- Read-only `ConditionProducts` resolver: identity lives on the parent, stock on the matching child; existing simple singles resolve as NM until migrated. Callers must identify singles before using the resolver.
- Finish remains part of the parent product identity, not a variation attribute. Only condition may be a variation attribute. Missing, ambiguous and wildcard variations are not silently resolved to another condition.
- No hooks, DB writes, attribute provisioning, migration, import/UI changes or deployment activation in this iteration.
- Standalone contract tests: `php tests/condition-foundation.php`. These use test doubles, not an actual WooCommerce installation.

Next stages: isolate explicitly triggered migration in a removable module; update game plugins, import, stock history and pricing to use condition variants before migrating production. Preserve parent IDs and historical references. Do not activate migration before all consumers support variable products.

## 0.9.0-alpha.2 — explicit condition variation writes

- `ConditionAttribute::provision()` explicitly provisions the global attribute and six terms. A newly created attribute may need a second request for WooCommerce to register its taxonomy. Existing conflicting definitions/terms are rejected, not rewritten.
- `ConditionVariationWriter::ensure(parentId, condition, sku)` reuses a matching variation or creates a new zero-stock, unpriced variation on an already-variable singles parent. The caller supplies the SKU and must serialize writes for the same parent. A simple product or a parent that still owns inventory is rejected.
- Preserves non-variation product attributes and existing variation stock/prices. No automatic import, migration, or provisioning hooks. No live products are touched by installing this build.
- Standalone writer contract test: `php tests/condition-writer.php`. These tests use test doubles; actual WooCommerce integration testing is still required.
- The future removable migration module must coordinate stock transfer, historical order references, SKU transfer, and crash recovery separately. Do not run migration until all existing consumers are variant-aware.

## 0.9.0-alpha.3 — removable migration preflight

- Read-only page under Værktøjer > Singles – standmigrering, accessible to manage_woocommerce. Nothing runs until the user opens a scan.
- Bounded keyset batches of 50 product IDs; recognizes generic and all currently registered game-specific legacy metadata. Excludes trash/auto-drafts, never treats variable products as simple migration candidates.
- Reports identity conflicts, missing fields, unsupported product types, unexpected child records, variation attributes, stock configuration, SKU lookup conflicts and invalid prices. A candidate is NOT a migration approval. Existing variable products are separately reported; this is not a full integrity audit.
- No migration, attributes, product writes, persistent options or checkpoints. Cross-batch duplicates, orphaned products without identity metadata, historical orders/refunds, price schedules, concurrent changes and other consumers need separate checks. The scan is not a snapshot.
- Temporary code lives entirely in `includes/Migration/ConditionMigration/` with one boot call. Remove the module, its test and the boot call after migration and verification.
- Standalone pure checks: `php tests/condition-migration-preflight.php`. Live WordPress/WooCommerce validation remains outstanding.

## 0.9.0-alpha.4 — legacy stock references and migration safeguards

- Permanent, read-only `LegacyStockReference::resolve()` resolves a historical simple product as itself or an explicitly recorded NM variation after migration. The parent marker `_nps_legacy_nm_variation_id` is permanent compatibility data, written only by a future verified migration. Missing, stale, conflicting or invalid references fail closed. No marker is written in this version.
- Existing legacy rollback refuses variable products before stock updates or deletion. Variant-aware rollback and reclassification are not implemented yet; they must never delete a parent containing other conditions.
- The removable preflight now flags simple products referenced by existing WooCommerce order line items (including refunds and all statuses; common line item tables for HPOS and legacy storage). Any such product needs separate handling. No order changes, no migration, no automatic stock redirection on refund.
- The order scan is read-only and not a concurrency guarantee. A migration must also block checkout and competing writers, account for reservations, revalidate and verify global integrity. Live WooCommerce testing remains required.
- Removal: keep `LegacyStockReference` and its marker; remove the temporary order scanner with `Migration/ConditionMigration` after verification.

## 0.9.0-alpha.5 — read-only product conversion plan

- Preflight includes a per-candidate NM conversion plan: keep the parent ID and status, move SKU and exact stock to NM, preserve regular/sale prices and sale dates, and inherit the parent's tax class. No SKU or stock is actually moved.
- Captures the observed active price, flags inconsistent prices, invalid sale periods, unexpected legacy references and nonphysical singles. Existing product attributes and catalog identity must remain on the parent.
- A deterministic fingerprint covers the captured source fields for later revalidation; it does not lock the database or certify unrelated metadata. A future executor must recheck preflight, duplicates, reservations and concurrent writes.
- Pure plan tests cover retained SKU, quantities, pricing, schedules, draft status and changed-source detection. No live WooCommerce conversion test or write path in this build.
- The plan, display and its tests are temporary and belong to the removable migration module.

## 0.9.0-alpha.6 — catalog conflicts and stock reservations

- The removable preflight checks each otherwise eligible source against all non-trashed product parents with matching stored card IDs, including products outside the displayed batch. A duplicate game/card/finish/language identity or ambiguous peer blocks the plan; no products are merged. SKU collisions are checked against both products and variations.
- Case and whitespace differences are treated conservatively. The existing identity resolver normalizes Pokémon JP/JA. This is not an external catalogue alias reconciliation: different stored card IDs or finish aliases are not automatically considered identical. Products with no identifying metadata remain outside the scan.
- Non-expired WooCommerce reservation records on simple candidates block migration, including orphaned records. Uses the database clock, matching WooCommerce's reservation expiration convention. DB read errors stop the scan rather than implying no conflicts.
- These checks are temporary and read-only; a later executor must recheck them while competing writes and checkout are excluded. SQL behavior/performance must still be verified against a real WooCommerce database. Standalone tests use database doubles.

## 0.9.0-alpha.7 — experimental real WooCommerce conversion

- Temporary `TestConverter` implements a one-product conversion through WooCommerce CRUD, with fresh preflight, source fingerprint revalidation, verification of the resulting NM stock/SKU/price and an explicit historical reference. It is intentionally callable only via WP-CLI in a local environment with an explicit test-only constant. No production entry point or automatic execution.
- A separate GitHub Actions workflow installs a disposable WordPress and WooCommerce with MySQL and exercises priced, unpriced, draft, scheduled-sale, rollback and stale-source fixtures. It uses current upstream releases; test environment is not the production plugin stack.
- The SQL transaction and cache flush in this prototype are for the isolated integration database only. They are NOT a production atomicity or concurrency guarantee. Production execution requires a durable recovery design, writer/checkout exclusion, verification of storage engines and plugin hooks/caches, and updated consumers.
- Remove this experiment and integration fixture with the migration module once the production implementation has replaced them.

## 0.9.0-alpha.8 — historical condition reclassification preview

- Permanent read-only `InventoryHistory::previewConditionReclassification()` plans moving the net positive quantities of a legacy normal transaction from migrated NM stock to a requested condition. The original stored lines are read without compaction. Existing target stock is retained; missing target variants are represented explicitly.
- Rejects rolled-back or already-linked transactions, negative/deletion lines, inconsistent identities or quantity chains, invalid variant references and insufficient NM stock. Later observed history or changed current stock requires confirmation; no individual specimen identity can be inferred.
- Pure planner tests exercise stock conservation, missing/existing variants, conflicts and confirmation. No admin button, actual stock writes, price updates or history writes in this iteration.
- IMPORTANT: existing normal transactions may remain appendable indefinitely for the same set. The future writer must seal the source against appending and compaction, coordinate rollback/reversal and atomically persist the correction. Revalidate under exclusion before every write. No automatic reclassification or hardcoded transaction IDs.

## 0.9.0-alpha.9 — experimental history correction and source sealing

- Linked condition_change records permanently seal the original normal transaction against reuse by same-set registration, list-time compaction and legacy rollback. A future reversal must retain the audit link. The existing schema is sufficient; no migration of history rows.
- Test-only `InventoryHistory::applyConditionReclassificationForTest()` revalidates the full approved preview and requires confirmation for observed subsequent changes. Moves exactly the historical net positive quantity, creates a missing variation if needed, and writes balanced negative/positive correction lines referencing the stock-bearing IDs and original lines. Original history remains unchanged.
- New variant SKU convention in this experiment: original NM SKU plus uppercase condition suffix; existing SKU and price remain unchanged. New variations remain unpriced pending pricing work.
- Real WooCommerce integration exercises existing/new targets, injected rollback, repeated execution rejection, sealed history and later same-set registration. No production action, no reversal implementation yet. SQL rollback and cache flushing are disposable-test-only; concurrency across existing writers and durable recovery remain unresolved.
- The production history writer must replace the experimental method; unlike the temporary catalog migration module, permanent history semantics must remain.

## 0.9.0-alpha.10 — experimental correction reversal

- Permanent read-only reversal preview validates paired, stock-neutral correction lines, original references, variant IDs and exact recorded ending stock. Observed later history on affected parents/variants blocks automatic reversal; unrecorded stock changes cannot be inferred. Conservatively treats same-second history as ambiguous.
- A guarded disposable-test writer records the inverse movement as a separate condition_reversal transaction, marks the correction reversed and retains all original and correction lines. Existing variations (including newly empty ones) remain; prices and SKUs are not changed. The original remains sealed after reversal and repeated reclassification remains blocked pending explicit repeat semantics.
- Real integration tests cover stock mismatch, successful inverse, injected partial failure, preserved history, duplicate reversal rejection and later recorded movements.
- No production execution path. The prototype assumes exclusive disposable database access; production coordination, checkout/reservations, variant-aware consumers, durable recovery and UI controls remain necessary.

## 0.9.0-alpha.11 — condition-aware catalogue read model

- Shared ProductIndex retains its existing card/finish/language key, parent ID, counts and simple-product stock/price fields. Adds product_type, conditions, total_stock, condition_error and legacy_editable. Condition rows have explicit stock-bearing IDs, stock, SKU, status, regular price and active price; zero-stock variations remain represented.
- Variable parents intentionally have null legacy scalar stock/price; aggregate stock is read-only. Invalid variation models return no partial condition list and an explicit error. No fallback to another condition's price.
- The legacy shared admin stock delta, absolute stock, price and hard-delete endpoints now reject non-simple products. Publish/draft status still belongs to the parent. Other writers and game-specific UI code require separate auditing; no production migration.
- Real WooCommerce integration verifies old simple read compatibility, migrated parent identity, independent NM/LP prices and quantities, zero stock, aggregate and invalid-model rejection.

## 0.9.0-alpha.12 — ordinary inventory history with condition

- Old inventory lines with no condition metadata are NM by definition, without modifying original history. A common HistoryStockReference resolves either historical parent IDs or explicit stock-bearing variation IDs; both are normal inventory history.
- Test-only stock registration validates explicit parent, variation and condition plus expected previous stock before any write. Existing variants only; batches contain at most 100 unique variations from one set/language. Uses ordinary normal transactions and same-user/set/language append grouping, preserving stand metadata through ordinary compaction. No separate condition_inventory transaction type.
- Reclassification preview accepts both legacy and explicit NM lines, rejects mixed non-NM history and duplicate resolved stock references. Current scope is NM-to-other-condition correction; general reclassification of mixed stands is not implemented.
- Real WooCommerce tests exercise distinct NM/LP lines, reused transaction, compaction, old NM display, explicit NM preview, stale and mismatched requests and injected rollback. Existing legacy rollback refuses variants pending unified variant-aware rollback.
- Writes remain local disposable WP-CLI only; production coordination, idempotency, reservations, variant creation, ordinary rollback and admin controls are outstanding. No production migration or deployment.

## 0.9.0-alpha.13 — unified ordinary inventory rollback

- One read-only rollback plan resolves historical implicit NM and explicit variant references via HistoryStockReference and groups by the actual stock-bearing product. Validates identity, contiguous quantities, current stock and observed later history before any writes. Does not compact or rewrite source lines.
- One ordinary rollback implementation creates the inverse history transaction and preserves recorded condition. A migrated creation rolls back only its NM quantity; the parent and other stands remain. Unmigrated simple creation retains existing delete semantics.
- Variant execution is still gated to disposable local WP-CLI integration tests. Simple-product rollback remains available, with its existing non-atomic production limitation. Test transactions cover injected failure, mixed NM/LP, old created-product reference, preservation of other stands and simple-product rollback.
- No production migration or variant admin write activation. Production-wide coordination and recovery remain required.

## 0.9.0-alpha.14 — missing condition during inventory registration

- An explicit null variation_id expects an absent non-NM stand, zero previous quantity and positive new quantity. Existing variants still require their exact ID and previous quantity. Duplicate stand requests, stale absence and planned SKU collisions fail before writes.
- One shared ConditionVariationWriter creation method for registration and reclassification. New non-NM SKUs use the existing NM SKU plus an uppercase condition suffix; NM keeps its original SKU. Existing SKUs and prices stay unchanged; new stands start unpriced.
- Test-only inventory registration creates missing variants inside the same disposable database transaction as the stock and ordinary history entries. Rollback uses the common path and leaves zero-stock variants in place.
- Tests cover missing stands, SKU collision, injected creation failure, retry rejection, normal history and inverse stock. No production writes, migration, or admin UI activation yet. Initial parent creation, production coordination, and stock/price endpoints remain outstanding.

## 0.9.0-alpha.15 — independent staged-price bug fix

- Shared automatic product creation from the stock field now persists a price already entered on the uncreated finish row, using the existing game price endpoint. An empty field remains unpriced; an explicit zero is saved.
- The row receives the new product ID even when saving the price fails; the price input shows the error and remains retryable. The confirmed saved value is updated only after a valid response. A newer edit made while the initial price save is pending is not overwritten and is handed back to the existing price handler.
- Applies to the shared stock-autocreate script, without changing condition logic, SKU rules, or the bulk import contract. Bulk creation already has a separate staged-price path; its independent error handling is not changed in this fix.
- Regression tests use the shared script's actual event handlers and simulated AJAX/DOM. No live webshop deployment.

## 0.9.0-alpha.16 — new product initialization

- Shared import service has a disposable-test-only new-product flow using the existing game builder draft contract and existing game-specific base SKU construction. A new draft becomes a variable parent, with exactly the requested initial condition, quantity, optional regular price, and explicit ordinary creation history.
- The common SKU policy records a base SKU on both newly initialized and migrated parents. Later conditions (including NM if initially absent) use the same policy. No empty NM variant is required and no existing SKU is renamed. This is intentionally not the future SKU redesign.
- New products do not receive a legacy migration marker. Rollback uses the same stock-bearing references and leaves empty condition variants/parent in place.
- Tests use a fixture game builder, not the five real media-fetching game builders. Production entry points, global write coordination, recovery, media side effects, UI and migration remain inactive.

## 0.9.0-alpha.17 — independent condition price and stock

- Common ConditionPrice validation/application used by new-product creation and the stand inventory writer. Optional expected/new regular price strings on the same mutation, decimal normalization without floats, blank distinct from zero.
- Existing stand supports price-only update (return 0, no inventory history), stock-only update, or combined update. Missing stand may receive staged price alongside its first positive stock. No phantom empty variant for a price-only request. Expected old values protect against stale edits.
- Preserve sale price/schedule if compatible; reject an incompatible regular price rather than silently removing a sale. Ordinary inventory rollback changes quantity only.
- Integration tests exercise price-only, zero, clear, stale price, combined failure rollback, initial staged price on absent stand and retained sale. Test-only writer remains gated; no production API or deployment.

## 0.9.0-alpha.18 — shared database write scope

- Common InventoryWriteScope replaces duplicated transaction handling for condition stock/price writes, new product initialization, reclassification, reversal, ordinary rollback and migration test conversion.
- A site-wide, connection-owned MySQL advisory lock serializes participating Singles writers across games. Checks required product and history tables for InnoDB, rejects nested scopes, verifies connection/lock ownership, commits or rolls back and releases the lock. A lost connection/unknown outcome must not be blindly retried.
- Integration tests use a second MySQL connection for actual lock contention and release, nontransactional-table rejection, nested-scope rejection and rollback. Existing business operation tests exercise the common scope.
- Not a global lock on WooCommerce checkout, other plugins, or unmodified legacy writers. Does not cover implicit commits, external cache/hook/file side effects, media network operations or request idempotency. Condition production entry points stay disabled. Existing simple rollback now uses the same DB scope; this can refuse unsupported database engines. Actual production database engine/permissions not yet verified.

## 0.9.0-alpha.19 — authenticated stand inventory admin endpoint

- The existing per-game AdminController registers one shared AJAX action, nps_condition_update_{game}, using its existing nonce and WooCommerce/edit-post capabilities. The game identity is verified under the same write lock as the stock/price change. A request is limited to 20 changes; no external provider lookup or image download in the write scope.
- One underlying stock/price implementation is shared by the admin and disposable integration entry points. The admin path uses targeted local product cache invalidation rather than a global cache flush, and requires transaction-safe set-summary tables. External object caches are rejected until reviewed. Returns transaction ID and fresh parent stock/price views, with a refresh flag if post-commit reading fails.
- Deployment gate NPS_CONDITION_ADMIN_WRITES is false by default. Do not enable on the live shop yet; legacy writers, checkout/reservations, recovery/idempotency, migration and the UI still need coordination. No new UI control or production deployment in this PR.
- Real WordPress integration tests exercise the disabled gate, capability rejection, wrong game, successful admin mutation and stale retry rejection. Direct service test, not yet HTTP/browser testing.

## 0.9.0-alpha.20 — authenticated condition history actions

- The shared inventory history page can preview an NM transaction's condition reclassification or the reversal of a prior correction. No write on GET. POST confirmation uses an action/transaction/target/plan-fingerprint-specific nonce; the exact plan, permissions and reservations are rechecked under the common write lock.
- The same correction and reversal implementations serve test and gated admin calls. Existing positive/negative history, warning confirmation, stock neutrality and immutable history semantics are retained. Admin calls use targeted local cache invalidation.
- Reservation checking is now a permanent shared StockReservations helper, also used by the removable migration preflight and ordinary admin stock updates. An observed unexpired reservation blocks a stock move; this does not exclude checkout races.
- Integration tests exercise authenticated preview/apply, unauthorized/wrong-game/stale/repeated requests, reservation rejection and reversal. No real browser/HTTP UI test yet. Gate remains disabled on production; full writer coordination, migration, production rollback and remaining UI/pricing work remain outstanding.
