# OmniSeller Hub — Master Architecture & Implementation Plan

**Version:** 1.0 | **Date:** 2026-12-15 | **Repository:** `mahditak-coder/omniseller-hub`
**Status:** Product direction approved; implementation must proceed by gated phases.

> This is an architectural and delivery contract, not evidence that existing features work. Findings from prior audits are hypotheses until verified against current source and tests.

## 1. Vision

OmniSeller Hub is a dependable, deliberately simple WooCommerce operations hub for catalog, central stock, orders, pricing, and supported multichannel publishing. It must reduce silent failures and manual corrections—not become an ERP or a collection of loosely connected features.

### Product principles
1. Correctness before feature breadth.
2. One central inventory; no channel-specific stock silos in the baseline.
3. WooCommerce-first for canonical commerce data and lifecycle semantics.
4. Channel adapters with explicit capabilities, not assumptions that all channels are equivalent.
5. Safe operations: preview, validation, idempotency, audit, classified retries, recovery.
6. Simple workflows and progressive UI; no speculative framework rewrite.
7. Incremental, testable phases with explicit approval gates.
8. Never claim an external operation succeeded without confirmation.

## 2. Scope

### In scope
- WooCommerce products/variations, safe bulk operations, central inventory, canonical orders.
- Phone/in-person manual orders represented in WooCommerce and attributed by source.
- Channel publication state, supported channel-specific content/price, operation queue and status.
- Pricing/campaign safety, operational history, basic actionable reports and limited notifications.
- Telegram adapter subject to API, hosting reachability, and controlled live verification.
- Bale adapter only after feasibility/API capability is documented.

### Explicitly out of scope initially
- ERP/accounting or CRM replacement; multi-warehouse; channel stock allocation; forecasting.
- Complex no-code automation; autonomous AI pricing/actions; mobile app.
- Broad SPA/REST rewrite solely for modernization.
- Torob, DigiKala, Snapp, Rubika or other unverified integrations in this approved scope.
- Specialized gold pricing; authoritative profit reporting without complete cost/fee/refund data.

## 3. Architecture decisions

### ADR-001 — WooCommerce is the source of truth
WooCommerce owns canonical product/variation data, SKU, base prices, orders, payments, customer records, central stock and native stock lifecycle. OmniSeller owns channel-specific overrides/state, remote identifiers, publication/sync state, jobs/results, audit, limited automation and aggregate operational views. Avoid duplicate canonical databases.

### ADR-002 — Single central inventory
One stock quantity per WooCommerce-managed product/variation. WooCommerce native stock reduction, restoration, reservations, backorders and order semantics remain authoritative wherever supported. Channels reflect sellable availability and publication policy; they do not own separate stock. Unpublishing a channel does not delete a product or consume stock. No fixed channel allocations in v1. If allocation is later justified, it must be an optional policy with reconciliation—not virtual warehouses.

### ADR-003 — WooCommerce order is canonical sale record
Phone, in-person and supported channel sales should become WooCommerce orders. Record normalized source (`website`, `phone`, `in_person`, `telegram`, `bale`, `other`). Never decrement stock independently in parallel with WooCommerce stock handling; avoid double reductions on status transitions.

### ADR-004 — Channel adapter capability contract
Adapters declare capabilities (publish, update, unpublish, media, buttons/links, availability/price update, remote lookup, metrics, idempotency/reconciliation). Unsupported functions must be visibly unavailable, not simulated. Core orchestration must not assume identical channel features.

### ADR-005 — Async work and safe retry
Reuse current queue/batch infrastructure after audit; do not create a competing queue. Operations need stable identity, target, actor, timestamps, progress, attempts, sanitized errors, retry class, idempotency key, and final/unknown state. Timeout after a remote request can mean success: reconcile where possible; otherwise mark `needs_reconciliation` and do not blindly retry.

### ADR-006 — Layering
UI validates and submits intents; application/domain services enforce invariants and permissions; adapters perform external I/O; job infrastructure manages retries/progress; persistence stores only additional OmniSeller state. No arbitrary direct side effects from UI handlers.

### ADR-007 — Progressive WordPress admin UX
Retain existing WordPress admin patterns. Add REST only for concrete async/structured needs; no wholesale SPA rewrite.

### ADR-008 — Torob excluded
Do not add Torob work during current roadmap. Reconsider only through a separate decision based on current official docs, eligibility, and verified feasibility.

## 4. Logical modules
1. Admin/UI: dashboard, product workspace, orders, pricing/campaigns, channels, operation center.
2. Domain/application services: bulk product actions, stock integration, order attribution, price/campaign orchestration, sync/publish, validation/permissions.
3. Channel adapters: Telegram; Bale only after feasibility; future channels without changes to core stock/order logic.
4. Operation layer: jobs, schedules, locks, dedupe, retries, cancellation where safe, progress, logs, reconciliation, stalled-job detection.
5. Persistence: WooCommerce canonical commerce data; small versioned OmniSeller tables/options for channel mapping/state, jobs, audit, rules/config.
6. Integration boundary: WooCommerce hooks/APIs, WordPress scheduling or existing Action Scheduler where available, external channel APIs.

## 5. Core data concepts
- **Product/variation:** canonical WooCommerce IDs, SKU, base price, stock, status.
- **Channel connection:** channel, enabled state, secure credential reference, connectivity/permissions, capabilities, sanitized diagnostics.
- **Channel product state:** canonical ID, remote ID, publication state (`draft/queued/published/unpublished/failed/unknown`), desired fingerprint, last confirmed state/time, optional channel content/price.
- **Operation:** ID/type/targets/actor/times/state/progress/attempt/retryability/sanitized error/correlation key.
- **Inventory audit:** linked WooCommerce event/order, reason, actor and before/after only when reliably observed; do not double-record native stock changes.
- **Price/campaign:** rule ID, target selection, validated inputs, preview, timezone-aware schedule, state, operation IDs, safe revert/conflict policy.
- **Order attribution:** order ID plus normalized source.

## 6. Required workflows

### Product/base-price change
Detect change → determine impacted channels → compute desired channel state and precedence → enqueue deduplicated work → adapter executes → persist confirmed/unknown/error result → show per-channel state. Never overwrite an active campaign discount with base-price sync.

### Stock change
WooCommerce remains authority → compute sellable state using native stock/backorder/reservation rules → update channel availability or configured policy → record result. Low stock must not automatically delete/unpublish unless an explicit channel policy says so.

### Manual order
Create via WooCommerce APIs/admin workflow → add items/variations and source metadata → set accurate payment/fulfillment status → rely on native stock lifecycle → test transitions/cancel/refund for double reductions or leaked reservations.

### Publish/update
Validate eligibility/prerequisites → preview → check remote mapping/dedupe → enqueue → adapter request → persist remote ID/result → reconcile timeout or mark unknown → per-item outcomes and recovery.

### Campaign
Validate in site timezone → preview targets/prices → enforce floors/limits → schedule both start and end → idempotent activation/expiration → replace/cancel old events on edit → recover missed cron/partial failure → conflict-aware revert so stale snapshots never overwrite newer manual changes.

## 7. Functional requirements

### Dashboard
Accurate WooCommerce-derived metrics; new/delayed orders, low stock, active campaigns, connection health, stalled/failed jobs. Every alert links to an action. Label stale/unavailable metrics.

### Catalog/bulk
Search and paginate products/variations by name/SKU/category/attributes. Preview high-impact bulk changes, validate per item, show rejected reasons. Avoid unbounded selectors. CSV import/export initially if adequate; explicit limits, row-level errors, no silent truncation.

### Inventory
Central WooCommerce-aligned stock; simple/variable products, parent-vs-variation stock, backorders and order transitions covered. Low-stock thresholds optional. No allocations or multiple warehouses in v1.

### Orders
Paginated/searchable WooCommerce orders; manual phone/in-person order flow; source attribution; only safe bulk status actions. Tracking, PDF invoices, labels and carriers are later scope unless already implemented and verified.

### Channels
Independent configure/test/enable/diagnose. Token validation is not connectivity or permission validation. Controlled test message requires explicit user action. Secrets never appear in URLs/logs/errors/export/source. Telegram API, channel membership/admin rights, update/media/rate limits verified. Relay/proxy only if needed and configurable. Bale remains unsupported until API/capabilities verified.

### Channel price/content
WooCommerce base price remains canonical. Optional simple percentage/fixed adjustment, explicit rounding, optional floor; preview; store calculation basis; prevent compounding. Display base, desired, last confirmed remote price and sync status. Margin floor only with trustworthy cost. Campaign precedence defined centrally.

### Campaigns
Preview, targeting/exclusions, floor/discount guardrails, start/end/cancel/edit, site timezone, safe reversion, conflict detection, partial results. External channel announcement optional and capability-dependent.

### Operation center
Unified job list for bulk edit, publish, sync, campaign, notifications. States: queued, running, succeeded, partially_succeeded, failed, canceled, needs_reconciliation, stale. Per-item outcomes, bounded backoff, retry classes, rate-limit respect, stalled detection. Cancellation only when safe; do not claim an in-flight remote call stopped.

### Audit/reports
Actor, operation, scope, time, before/after where appropriate, result, correlation ID; sanitized and paginated. Revenue distinct from profit. Profit only with complete cost, fees, refunds, taxes and relevant cost model. Attribution labels reflect observed data, not guesses.

### Simple automation
Initially low-stock, new-order, failed/stalled-sync alerts and campaign lifecycle. Delivery must be real and verified; a log entry is not a notification. No generic rule builder or autonomous price changes.

### UX
Product workspace consolidates core details, central stock, channel prices/content, publication and history. Searchable paginated selectors, setup checklist, coherent Persian statuses, accessible responsive admin. No redesign that conceals incomplete functionality.

## 8. Security and lifecycle
- Least privilege; separate sensitive price/stock/publish/settings capabilities where practical.
- Check capability and nonce on every mutation; nonce is not authorization.
- Validate/sanitize input, contextual escaping, prepared queries, WordPress/WooCommerce APIs.
- Secure credential storage and key lifecycle review; never log secrets.
- Protect expensive actions; sanitize API errors.
- Deactivation vs uninstall clearly distinguished. Deactivation must safely handle plugin-owned scheduled work; uninstall cleanup is explicit and migration-aware.
- Settings export excludes secrets by default; importing requires secret re-entry or secure handling.

## 9. Quality gates and tests
1. Static review: compatibility, escaping, permissions, query safety, hooks.
2. Unit tests: pricing, rounding, precedence, timezone, dedupe/idempotency, retry classes, attribution.
3. Integration tests: WooCommerce product/variation/order lifecycle, reserve/reduce/restore, hooks, campaign scheduling.
4. Adapter contract tests: capabilities, normalized errors, remote IDs, duplicates, unknown outcomes.
5. Queue tests: partial failure, retries, lock expiry, concurrency, cancellation, cron delay and recovery.
6. Regression test for every confirmed defect.
7. Manual sandbox/test-channel verification; no routine production side effects.
8. Security tests: unauthorized actions, nonce failure, tampering, secret leakage, exports.
9. Upgrade/migration tests from supported plugin versions.

Each phase: baseline recorded; tests for changed behavior; no unexplained regressions; external/manual checks documented; no claim of live success without evidence.

## 10. Roadmap and gates

### Phase 0 — Baseline and defect verification (audit only)
Record branch/commit/version/environment; inventory modules, schema, hooks, cron, queues and tests; run baseline; reproduce reported issues; classify confirmed/likely/not reproduced/already fixed/out of scope; identify migration risk. **Exit:** evidence-backed defect register and prioritized plan; no production behavior changed.

### Phase 1 — Financial/scheduling safety
Fix direct-price semantics, repeated market-suggestion compounding, base/channel/campaign precedence, site timezone, start/end scheduling, edit/cancel/reschedule, conflict-aware rollback, batch isolation and tests. **Exit:** duplicate actions are safe; campaigns verified through edit/cancel/missed-cron/partial-failure scenarios.

### Phase 2 — Central stock and canonical orders
Trace all stock writes; repair reserve/release; align native WooCommerce lifecycle; test simple/variable, backorder, cancellation/refund; normalized attribution; safe manual order; remove channel allocation from baseline UX/core after migration review. **Exit:** one stock truth, no double reduction/leaked reservation, manual order creates canonical WooCommerce order.

### Phase 3 — Operation center
Reuse queue; per-item outcomes/progress/correlation/actor; retry classification/idempotency; unknown state; stalled jobs/cron health; safe retry; localized status. **Exit:** partial success visible, retries safe, unknown results not blindly replayed.

### Phase 4 — Channel sync and Telegram feasibility
Adapter capabilities; desired-state fingerprint; sync triggers and dedupe; per-product/channel status/drift; verify Telegram reachability, permissions, publish/edit/media/rate limits and controlled test; persist remote IDs and reconcile timeouts. Bale feasibility spike only. **Exit:** tested change yields confirmed result or explicit failure/unknown; no fake support.

### Phase 5 — Product operations and channel pricing
Search/pagination; preview bulk changes; simple channel adjustment and floor/rounding; store calculation basis; show base/desired/confirmed price; campaign precedence; CSV import/export with row errors. **Exit:** preview/apply/audit/retry safe; formulas tested; channel price never changes base price unintentionally.

### Phase 6 — Product workspace/dashboard
Unified product workspace, truthful actionable dashboard, setup checklist, filters/empty states/localization. Retain WP admin patterns. **Exit:** operator can understand product and channel state in one view; metrics have sources/freshness.

### Phase 7 — Campaigns, reporting, notifications
Campaign lifecycle/guardrails; WooCommerce sales summaries; inventory value with validated costs; profit only with complete model; real notifications; audit retention. **Exit:** reports reconcile; queued/logged/delivered distinguished.

### Phase 8 — Future (separate approval)
New adapters, multiwarehouse, allocation, purchasing, advanced automation, AI with approval gates, mobile/API expansion. No Phase 8 without explicit product decision.

## 11. Reported audit defects to verify
These are hypotheses, not confirmed defects until source evidence and tests exist.

**P0 money/stock:** direct-price mode reportedly invokes percentage semantics; market suggestion compounds; channel sync stale/overwrites campaign; campaign end not scheduled; timezone wrong; reserve path disconnected; channel allocation overwrites other channels; batch worker blocks independent items.

**P1 operations:** campaign edit loses category; orders capped at 30; selectors fixed-size; Telegram token validation treated as connectivity; retry duplicates uncertain remote outcomes; notification only logs; variations omitted from automation; localization inconsistent; cleanup leaves tables/events.

For every finding record exact file/function/line, reproduction, severity, test, fix commit/PR and status.

## 12. Decisions to resolve in Phase 0
- Supported PHP/WP/WooCommerce versions (README currently claims WP >=6.0, tested 6.8, PHP >=8.0, WC >=8.0; verify current code/tests and compatibility policy).
- Current queue mechanism and whether targeted refactor suffices.
- Native stock reservation and Action Scheduler availability/use.
- Telegram remote mapping and supported edit types.
- Bale API status/eligibility.
- Schema and upgrade paths.
- Existing campaign/base price interactions.
- CSV vs XLSX dependency/need.
- Actual notification providers.
- Existing capability/role model.

## 13. OpenCode execution contract

OpenCode is an implementation agent, not a one-shot rewrite tool.

1. Read this plan and source/tests; inspect branch and working tree; preserve user changes.
2. Work on a dedicated branch or explicitly designated branch.
3. Begin each phase with a bounded plan, file list, evidence and risks.
4. Implement one coherent subtask at a time.
5. Add/update tests; run focused tests, full available suite, static checks.
6. Report exact commands/results and skipped checks/blockers.
7. Review diff for unrelated edits, secret leakage, migrations and compatibility.
8. Commit only when authorized; otherwise leave changes uncommitted.
9. Never deploy, alter production, send live channel messages, change live prices or create live orders without explicit approval.
10. Stop at phase boundaries and report; do not silently proceed.

**Forbidden:** fabricated tests/live success; giant rewrite; bypassing WooCommerce stock semantics without evidence/tests; secrets in code/logs; blind retries; “success” when only queued; unjustified dependencies; destructive cleanup without migration review; out-of-scope channel implementation.

### Required phase report
- Phase/task and outcome
- Evidence-confirmed findings
- Changed files and rationale
- Exact tests/commands and results
- Tests not run and why
- Migration/backward-compatibility notes
- Security/operational risks
- Remaining issues and next bounded task
- Explicit whether production/live systems were touched (normally no)

## 14. Definition of done
An operator can manage core product data and central stock; create canonical manual orders without stock corruption; preview/apply bulk pricing safely; publish/update supported channels without duplicates; see per-channel current/stale/failed/unknown state; recover safely; schedule/end campaigns in site timezone; understand accurate operational status/audit; and add a future adapter without redesigning inventory/order core.

**North-star:** fewer silent failures, fewer manual corrections, one stock truth, safe money operations, understandable workflows—not maximum feature count.

## 15. First task after approval
Run **Phase 0 only**: audit current repository against this plan, verify reported defects, record evidence and test baseline, then return a prioritized Phase 1 patch plan. Do not modify production code during this audit-only phase. Phase 1 implementation starts only after review/approval of Phase 0 findings.
