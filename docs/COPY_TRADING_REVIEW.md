# Multi-Broker Copy Trading — V1.1 final review / isolated sandbox

Scope: `review/multi-broker-copy-trading-20261203`. No deployment, merge, Demo access, Production configuration change, broker request or live database operation was performed. Only the physically guarded local PostgreSQL database `127.0.0.1:5433/leobot_financial_disposable` was used for migrations/tests.

## Architecture audit

- Laravel 13.40.0; existing session authentication, role-based `admin` middleware, member PIN middleware and CSRF protection are reused. No new application dependency is required.
- Existing MT5 module and Windows bridge are read-only display components. They are unchanged and never used to send orders.
- Deployment architecture was inspected from repository files: Render-compatible Linux Docker image, PHP 8.3/Apache, Node frontend build, explicit additive migrations and externally configured secrets. No Render service or live database was contacted for this task.
- Existing queue infrastructure is Laravel's database queue by default. New jobs use the separate `copy-trading` queue; no worker or scheduler was activated on any server.
- Existing staking, deposits, withdrawals, wallet ledger, generation, Magic, restaking, referral mapping and all profit split policies remain unchanged. New production code writes only module-prefixed `copy_*` tables; it does not import financial settlement/wallet services.
- Existing dashboard/navigation edits add only Copy Trading links/cards. Test baseline changes preserve new default settings/broker rows across disposable-database truncation.

## V1.1 review findings and verified fixes

Starting point: `c77db9c`. Five new tests failed against that starting code: stale queued entry after Member Stop/restart; stale queued entry after Global OFF/ON; ignored account intent on activation; close-before-open delivery; and missing saved master/mode selections. Cross-member ownership checks already existed; the account-intent fix adds consistency between the displayed account, subscription and consent rather than claiming a pre-existing cross-member authorization bypass.

- Member subscriptions are keyed by their actual account ID. Account cards, dashboard anchors, strategy selections, lot modes and consent targets are checked using deliberately different account/subscription IDs and foreign-member records. Consent requires an explicit matching account ID. Country comes from that account's independently reviewed record; expired verification is displayed as expired and cannot enable the activation button.
- Open operations capture their source master and exact consent. Operation and position deduplication is scoped to subscription **and master**, so a new master cannot collide with an old master's reused signal/position identifiers.
- Global OFF, emergency pause, member pause/stop, broker/master policy changes and evidence re-review durably cancel pending entry submission. Re-enabling/restarting cannot replay an old queued entry. A 60-second entry-signal TTL rejects delayed entry work even when a fresh heartbeat arrives later.
- Cancellation does not discard unknown fill state. Workers read back prior sandbox results before deciding whether an entry may be submitted. Reconciliation-only can record an earlier acknowledged result, but never submit an entry. Absent cancelled sandbox entries become blocked. Strategy/risk changes wait for unresolved entries to be reconciled.
- A close arriving ahead of the open worker cancels the pending open. If an earlier simulated open acknowledgement was lost, the close reconciles that existing result and closes it; it does not create a new entry after OFF/Stop. Retries do not overwrite a member's stopped status.
- The simulator itself now rejects non-local/non-testing use even if instantiated directly. Broker source, ownership metadata, fee disclosure and future/stale/unlabelled heartbeat checks fail closed. Risk and activation gates are rechecked at execution. Administrative signal/heartbeat/reconciliation authority is rechecked inside the shared controls transaction.
- The negative-test helper now asserts rejection outside its exception handler, so an assertion failure cannot be mistaken for an expected application rejection.

OFF/Stop guarantees are relative to the committed controls transaction. A worker already holding that lock may finish **before** OFF/Stop can commit; after commit, no fresh sandbox entry from a cancelled intent can be submitted. Existing result readback is distinguished from fresh execution. This is local database/simulator evidence, not a guarantee about any unimplemented external broker API.

The operation-intent/master fields and indexes were refined in the existing **unreleased review migration**. V1.1 is tested on a freshly recreated disposable schema. An existing local `c77db9c` review database must be recreated; this is not an additive upgrade/backfill plan for a data-preserving deployed database. No deployed migration was changed or run. Any future rollout/upgrade requires a separate owner-approved additive migration and legacy intent quarantine plan.

## What is implemented

- Exness, RoboForex and IC Markets cards plus configurable additional brokers; no invented partner/strategy IDs or subscription links are seeded.
- Global OFF by default, mandatory company IB ON by default; all brokers OFF and native adapters unavailable by default. Per-broker `inherit`, `required`, `optional` policy. Global mandatory IB always overrides optional broker settings.
- Encrypted broker API tokens, master and follower account references using Laravel encryption. Secret fields are write-only in forms and omitted from HTML view data. No broker trading password, withdrawal credential, custody account or member-funding mechanism is collected.
- Master strategies, strategy IDs, platform metadata, official-domain HTTPS referral allowlist, symbol mapping, jurisdiction approval reference/expiry, country list, fee disclosure and master ON/OFF.
- Ownership/IB via independently obtained official partner records: account fingerprint, actual member ID, country, currency, account type, lot units, document digest, source URL, partner ID and expiry. A different active administrator must review the record. This is human-reviewed evidence, not an automatic broker API check. No member IB claim is accepted.
- Expired/rejected/pending/mismatched ownership, company IB, stale heartbeat, missing jurisdiction approval, missing consent, unavailable adapter and policy drift all fail closed on activation and again at execution.
- States: account pending verification/verified/rejected; subscription verified/connected/active/paused/stopped. Current state, safe errors and heartbeat are shown without exposing account numbers.
- Immutable consent records include country, policy hash, complete risk/fee disclosure and disclosure version. Four explicit acknowledgements are required. Country must match independently reviewed evidence and the broker's approved-country list.
- Sandbox equity-proportional and fixed-lot modes; cent/standard monetary normalization and independently reviewed standard-lot units per broker lot. Maximum lot is enforced after unit conversion; volumes are rounded down to the sandbox 0.01 step. Risk caps never round an undersized trade up.
- High-water-mark drawdown and daily-loss checks pause new entries; symbol mapping and fresh verified simulator metrics are mandatory.
- Transactional signal outbox, payload conflict detection, unique master-position protection, queued workers, reconciliation before resubmission, bounded retries, fail-safe pause and manual reconciliation-only control. No reconciliation-only action submits an order.
- Global OFF/emergency/broker/master OFF and member pause/stop serialize against execution through a shared controls lock. OFF blocks new entries and activation. Supported close operations remain available after OFF, expired IB, emergency pause or member stop. Member Stop does not silently liquidate existing positions.
- Broker commissions have a separate `copy_broker_commissions` table with provider-reference uniqueness. No commission import/API has been invented; no records are credited to wallets or profit sharing.

## Adapter truth and live readiness

| Broker | Shipping live adapter | Credentials / authorization | Live E2E evidence |
|---|---|---|---|
| Exness | Unavailable, fail closed | Not supplied/verified for this module | NOT VERIFIED |
| RoboForex | Unavailable, fail closed | Not supplied/verified for this module | NOT VERIFIED |
| IC Markets | Unavailable, fail closed | Not supplied/verified for this module | NOT VERIFIED |
| Additional brokers | Unavailable by default | Owner/provider verification required | NOT VERIFIED |
| Authorized MT5 fallback | Local/testing simulator only | No real terminal or trading credentials used | Simulated tests only |

`UnavailableNativeCopyTradingAdapter` deliberately cannot connect, execute or report successful subscriptions. Broker API availability, partner API scopes, native copy-product eligibility, strategy provisioning, OAuth/delegated authorization and commercial agreements were not independently verified; no endpoints or successful API integrations are fabricated.

The `SandboxCopyTradingAdapter` is a simulator with a persistent sandbox-order journal, not a terminal bridge. It cannot run in `production`/`staging`, even if its environment flag is mistakenly enabled. It is not evidence of an actual broker fill. No live order execution adapter is shipped.

Before any live implementation: obtain official product/API documentation, broker-approved delegated trade-only authorization and idempotency semantics; independently verify company partner IDs/records; provide real master/strategy IDs and official referral links; establish broker-native readback/reconciliation and exit support; validate broker-side ownership, account currency/type/contract sizes and country eligibility; complete real sandbox/demo broker E2E testing. Existing investor/read-only MT5 credentials cannot authorize copying.

## Regulatory and operational blockers

No license, country eligibility, broker API permission, IB/copy-product agreement, fee agreement or production strategy was verified. Default country lists are empty and compliance approvals are OFF. Real rollout requires documented legal review for company/provider/member jurisdictions, broker terms and IB eligibility, fee/risk disclosure and data-protection/retention rules. Admin review fields record an authorized review; they do not constitute a legal opinion or a license.

The simulator supports USD metrics, open and full-close events, and a 0.01 volume step. Multi-currency conversion, real broker instrument constraints, partial fills/closes, SL/TP updates, hedging/netting differences, slippage and external broker outages require a documented authorized live adapter and further broker E2E evidence. Do not enable this review module for real accounts.

## Local testing / recovery

Use only the existing disposable test environment:

```bash
source /workspace/.leobot-env/activate
source /workspace/.leobot-env/test-env
php artisan test --compact tests/Feature/CopyTradingTest.php tests/Feature/CopyTradingExecutionTest.php tests/Feature/CopyTradingConcurrencyTest.php
```

The tests enforce physical database identity before any destructive test operation. All broker records, consent and fills in fixtures/screenshots are synthetic and visibly sandbox-only.

For a separately authorized local sandbox review, set `APP_ENV=local` and `COPY_TRADING_SANDBOX_ENABLED=true`; keep all actual broker credentials absent. Apply migrations only to an isolated database. Use Admin → Copy Trading to select the sandbox adapter; create a synthetic master/account; submit and separately review synthetic evidence; record a simulated heartbeat; configure member risk, connect and explicitly consent. Use only the admin sandbox signal form. Do not apply these steps on Demo or Production.

An approved local test worker can process only this queue:

```bash
php artisan queue:work --queue=copy-trading --tries=5 --timeout=30
php artisan copy-trading:recover --limit=100
```

Recovery requeues only old queued/uncertain operations and rechecks execution gates; it never enables the feature. Entry signals older than 60 seconds are blocked rather than replayed; supported closes and result readback remain available. Failed operations require administrator reconciliation-only review before any manually authorized subsequent signal. Operation IDs, not credentials, are stored in queue payloads. Keep the database queue `retry_after` greater than the worker timeout. No scheduler/worker provisioning is included in this change.

## Verification evidence

See `COPY_TRADING_TEST_RESULTS.md` for final test counts and responsive captures. Screenshots are rendered authenticated Laravel responses from disposable fixtures, opened in local Chromium, not screenshots of a live broker or deployed site.

## Remaining blockers (unchanged in V1.1)

Official native APIs, product-specific scopes/idempotency/exit guarantees, broker-approved trade-only authorization, company partner IDs/referral links/strategy IDs, real IB/ownership records and regulatory permissions have not been supplied or independently verified. No real broker credential, connection, order or fill was used. The only shipping executable adapter is a clearly labelled local/testing simulator; it does not call an MT5 terminal. Real adapters remain unavailable, default Copy Trading remains OFF and default mandatory company IB remains ON.

A real MT5/copier demo bridge, symbol-specific contract/volume specifications, multi-currency conversion, partial fills/closes, SL/TP, broker-native subscription lifecycle, external crash ambiguity, external reconciliation and operational monitoring still require authorized documentation, implementation and actual broker sandbox evidence. USD synthetic metrics and the simulator's 0.01 lot step are not an assertion of broker compatibility. Country approval fields are review records, not verified licenses or a legal opinion. No purchase, paid service, deployment or merge is authorized by this report.

## GitHub security check blocker

Draft PR #1: https://github.com/jasmeet47/leobot-mlm/pull/1

GitHub Actions run https://github.com/jasmeet47/leobot-mlm/actions/runs/47081857591 failed at **Audit PHP Dependencies** before CI tests ran. Laravel framework 13.40.0 is affected by GHSA-cq3g-fj94-c8p3 (empty array key validation bypass); the first fixed 13.x release is 13.43.0. Local test results above remain actual passes, but CI validation is NOT complete and CODE_REVIEW_READY=NO. SANDBOX_READY=YES applies only to isolated synthetic local tests.

A temporary proposed lockfile updates only laravel/framework to 13.43.0. It has not been applied: AGENTS.md line 27 explicitly requires owner approval for dependency changes. No audit exception or workflow bypass was added. After approval, install the patch, rerun all tests and obtain passing GitHub checks before declaring review readiness.

# V2 — Company-controlled one-click sandbox review

This section supersedes V1/V1.1 member-selected strategy/risk behavior described above. V1 history remains for audit context. No live broker support is asserted.

## Ownership and member flow

Admin chooses the single company master (including its Bot strategy ID), equity/fixed sizing, maximum lot, drawdown, daily loss, cross-broker switch and slippage. Per-broker symbol mapping and synthetic instrument specifications remain Admin-only. Settings/specification changes increment a policy revision, cancel queued entry intents and pending orders, and pause active subscriptions. Execution recomputes the company-policy hash; client values cannot override it. Default Copy Trading remains OFF, cross-broker OFF, mandatory company IB ON, real adapters unavailable.

Members select broker/account, submit no broker password, obtain independent ownership/IB review, click Connect Account, read risk/fee/jurisdiction disclosures and click START COPY TRADING. No strategy, lot or risk editor is rendered. The legacy preparation endpoint rejects trading-parameter fields; the underlying service rejects any master/risk differing from the company policy. Accounts/subscriptions and consent remain bound to the authenticated owner. Pause/Stop rights and history persist. The company Bot/EA is not changed.

Profit/Loss is explicitly unavailable until independently verified broker P/L exists. Sandbox actions do not generate real P/L, wallet credits, fees or profit distributions. No successful real broker connection/subscription/fill is simulated as live.

## Separate Master Trade Publisher design and implemented boundary

`CompanyMasterPublisher::detect` compares explicitly synthetic, immutable-key snapshots and derives opens, pending placements/triggers, SL/TP modifications, proportional partial closes and full closes. Increases/reversals require a new source identity. `publish` requires active Admin authorization, explicit sandbox mode, the selected company master, fresh capture time, sequential publication, immutable event IDs and matching replay hashes. Durable publication and operation IDs are committed atomically; a gap fails closed for reconciliation. No member publisher route exists.

This is a **local synthetic publisher boundary**, not an MT5 terminal integration. A future separately authorized read-only Windows observer would attach to an independently verified dedicated terminal, filter the company EA magic/strategy identity, keep durable checkpoints and normalize broker events into this boundary. It must not modify the EA. Actual terminal polling, authenticated external ingestion, broker product authorization and live execution are deliberately not implemented or connected in this review; they require owner approval and official broker evidence. Polling snapshots can miss transient events; a real observer requires deal/order history reconciliation. Do not present this boundary as live automatic copy trading.

## Execution and broker constraints

- BUY/SELL opens and four synthetic pending types: buy/sell limit and buy/sell stop. A pending record is not a fill. Only a company trigger plus a fresh matching quote can transition it; expiry, cancellation, OFF/Stop or changed consent prevents entry. Unsupported pending types fail validation.
- Company SL/TP prices are mapped through the configured price scale. Modifications require the exact source position and fresh quote; out-of-order completed adjustments cannot overwrite newer protection. OFF/Stop/expired IB permits tightening an existing SL with unchanged TP, supported partial/full exits and reconciliation, not risk-increasing modifications.
- Partial close volume floors to the instrument step. A below-minimum close or remainder is skipped, never increased or silently converted to full close. Reconciliation writes absolute remaining volume, preserving idempotency.
- Equity sizing uses standard/cent monetary normalization, source/destination lot units and contract-size ratio. Both company max lot and instrument max cap apply before volume-step floor. A below-minimum order is skipped. Fixed mode means Admin-configured destination broker lots. Instrument specs are synthetic Admin inputs, not verified live broker specifications.
- Only USD (including USD cent accounts) is supported. Missing/non-USD conversion, specifications, mapping, quotes, ownership/IB, consent, jurisdiction, heartbeat or current policy fails closed. No FX rate is invented. Price scale and slippage basis points reject incompatible quotes. Live tick sizes, stop/freeze distances and actual execution/slippage evidence remain broker-integration blockers.
- All worker/control paths retain the global serialization lock and source-master idempotency. Cancelled entries do not resurrect after ON/restart; prior simulated results can still be reconciled and exited. Existing multi-process duplicate/race/crash recovery tests remain enabled.

## Schema and protection

V2 adds an additive Copy Trading-only migration: company policy/revision, broker specifications, position protection/pending metadata and publisher event records. On upgrade it switches Copy Trading OFF, cancels queued entries and pauses subscriptions; existing positions/history remain. Existing positions must be reconciled/closed before changing their company master or risk. No automatic deployed migration, worker provisioning, Production change or rollout is performed.

Dependencies, existing MT5 bridge/Bot, wallet/ledger, deposits/withdrawals, staking, recorded profit splits (including 67/30/3), generation and Magic source files remain unchanged relative to c784a8309ad2a8cc48702d68761fb335a9dc52b5. No paid services, external broker connection, live DB, Demo, Render deployment or merge is used.

## Remaining blockers

Official broker/product-specific authorizations, API scopes, company partner/strategy IDs, independently obtained IB/ownership records, actual broker sandbox credentials and end-to-end proof, native lifecycle/reconciliation, real read-only terminal observer and regulatory approvals remain absent/unverified. Multi-currency FX conversion, symbol tick/stop constraints and partial-fill/netting behavior require official specifications and further isolated implementation. BROKER_NATIVE_READY=NO, LIVE_READY=NO, PRODUCTION_READY=NO.
