# MT5 Live Trading Display — isolated implementation audit

> Historical pre-deployment audit. The owner subsequently approved Beta and Production deployment with the display OFF. See [current deployment status](MT5_DEPLOYMENT_STATUS.md); the original no-deployment/Production-unchanged entries below describe the state before that follow-up approval.

Date: 28 November 2026 (IST). Branch: `feature/mt5-readonly-bridge-20261128`.
Base commit: `0f7637ed01753c678dd7e88f63f8cf1670f3c59b`.

## Outcome

The module is implemented for controlled Beta acceptance. It has **not been deployed, merged, remotely migrated or activated**. No Production or Demo resource was accessed or modified for this task. No live investor credentials were used. No paid service was purchased. Feature defaults OFF; no MT5 account is selected by the migration.

| Requested report item | Result / evidence |
|---|---|
| MT5_ADMIN_PANEL | IMPLEMENTED: existing active-admin RBAC/CSRF, account settings, encrypted credential inputs, global OFF/ON, selection, visibility, all metric/column switches, 5/10/15/30/60s polling, async test, connect/disconnect, heartbeat and sync status. Admin status polls without losing form edits. |
| MT5_READ_ONLY_CONNECTOR | IMPLEMENTED: owner-operated Windows bridge, official free Python MT5 SDK, authenticated HTTPS/HMAC, timestamp/nonce/sequence checks, retries/backoff, private provisioning and rotation. Actual Windows/broker connection acceptance is **PENDING**. |
| MT5_ACCOUNT_SWITCHING | AUTOMATED PASS: per-account authenticated snapshots; selected account switches correctly without exposing another account's data. Separate Windows terminal instances are required. |
| LIVE_TRADING_DISPLAY | IMPLEMENTED / MOCKED BROWSER PASS: account metrics, open positions, closing deals and UTC realized daily/weekly/monthly profit; connected/stale/disconnected status; server-side field filtering; client stale watchdog and fetch timeout. No fabricated feed is shipped or seeded. |
| CREDENTIAL_SECURITY | AUTOMATED PASS: Laravel encryption for login, investor password and signing secret; masked/blank credential inputs; password whitespace preserved; sensitive fields excluded from flashed input; owner-only private token file; no secret in public responses/views/audit events. |
| FINANCIAL_DATA_ISOLATION | AUTOMATED PASS: no wallet/deposit/staking/withdrawal/income service integration. Existing member balance records and ledger remain unchanged during ingestion tests. No payout, financial activation or distribution endpoint is called. |
| TEST_RESULTS | Final test counts and validation results are recorded below. |
| DEMO_UNCHANGED | YES. No Demo access, deployment, migration or setting change. |
| PRODUCTION_UNCHANGED | YES. No Production access, deployment, migration or setting change. |
| BETA_DEPLOYMENT_READY | CODE/LOCAL TESTS READY, subject to owner approval, isolated Beta configuration, trusted ingress TLS verification and real Windows investor-session acceptance. Not a claim that a broker feed has already connected. |
| READY_FOR_OWNER_APPROVAL | YES — for a supervised **Beta-only** deployment and acceptance test; not Production release approval. |

## Tests and limits of evidence

- Full Laravel suite: **746 passed**, **5148 assertions**, no failures/errors in the final run.
- MT5 plus existing quick-link HTTP suite: 21 tests passed, covering RBAC, default OFF, stored encryption, secret masking, CSRF, replay, strict sequence, timestamp/signature/TLS failure, rotation, account identity/revision, connection failure, field filtering, visibility and rate limiting.
- Python collector suite: 5 tests passed with a mocked MT5 SDK. Covers trading-enabled/wrong-account rejection, read-only collection, exclusion of broker deposits from trading profit, numeric validation, credential redaction and bounded retries.
- Playwright/Chromium static rendered previews: admin and public display at 390px and 1440px passed without horizontal document overflow or JavaScript exceptions. An old capture is relabelled Stale by the client watchdog. The previews used clearly named test fixtures and intercepted/blocked external resources; they are not a live broker feed or an authenticated remote Beta test.
- Pint and `git diff --check` passed. PHP dependencies were not changed.
- Migrations were applied only on the asserted disposable PostgreSQL database `127.0.0.1:5433/leobot_financial_disposable` for tests. There is no remote migration evidence because no remote migration was authorized or attempted.

## Security trust boundary and remaining owner acceptance

The trusted Windows collector checks the exact login/server and rejects `trade_allowed=True` or missing information before and after collection. Laravel verifies the owner-provisioned bridge, schema, digests, freshness, sequence and read-only assertion. It cannot independently certify broker truth or investor-password type. A broker-disabled account using a master password can also report trading disabled; genuine investor credentials and a trusted PC are mandatory. A compromised bridge/token could forge read-only display data, but has no order, wallet, deposit, withdrawal or settlement interface through this module.

After owner approval, perform the setup in [MT5_WINDOWS_BRIDGE_SETUP.md](MT5_WINDOWS_BRIDGE_SETUP.md) against Beta only. Verify TLS ingress configuration, genuine investor login, failed master-login rejection, broker/account identity, actual balance/position/history comparison with the terminal, two-account switching, Windows restart/clock failure, cold start, disconnect/stale transitions, Public/Members/Hidden controls and mobile use. Keep global display OFF until the owner approves activation. Production remains out of scope.

## Database/schema changes

`2026_11_28_133414_create_mt5_readonly_bridge_tables.php` creates four MT5-only tables and adds `selected_account_id` to the existing MT5 setting. Existing MT5 visibility is reset OFF during this migration. No financial table, financial migration, existing financial row, package rule, income percentage, account role, queue or scheduler configuration changes.

## Complete changed-file list

### Backend / infrastructure

- `app/Console/Commands/ProvisionMt5Bridge.php` — private, owner-authorized local/Beta token-file provisioning and rotation.
- `app/Http/Controllers/Admin/Mt5LiveController.php` — settings, status, controls and account selection.
- `app/Http/Controllers/Mt5BridgeController.php` — signed control, snapshot and failure endpoints.
- `app/Http/Controllers/Mt5DisplayController.php` — safe audit event for existing toggle; formatting only otherwise; legacy placeholder endpoints preserved.
- `app/Http/Middleware/AuthenticateMt5Bridge.php` — TLS, signing, body limit, timestamp and nonce/replay protection.
- `app/Services/Mt5LiveService.php` — MT5-only status and server-side public field/column filtering.
- `bootstrap/app.php` — exclude MT5 credentials from flash and preserve investor-password whitespace.
- `config/mt5.php` — explicit trusted ingress CIDRs and payload cap.
- `database/migrations/2026_11_28_133414_create_mt5_readonly_bridge_tables.php` — additive MT5-only storage, default OFF.
- `routes/api.php` — stateless signed bridge endpoints with separate throttle namespace.
- `routes/web.php` — protected admin routes and visibility-aware display routes.

### Frontend

- `resources/views/admin/mt5-live.blade.php` — multi-account admin console, status polling and configuration.
- `resources/views/admin/mt5-settings-form.blade.php` — reusable blank/masked credential and per-field form.
- `resources/views/mt5-live.blade.php` — responsive, no-store, text-only rendered data display and stale watchdog.
- `resources/views/admin/dashboard.blade.php` — existing MT5 card links to account manager.
- `resources/views/member/dashboard.blade.php` — existing MT5 link points to the real display; no financial card/calculation change.
- `resources/views/partials/lumiflowon-financial-nav.blade.php` — admin MT5 Live Trading Display menu.

### Bridge / tests / documentation

- `bridge/mt5/bridge.py` — Windows collector and authenticated transport; no execution API.
- `bridge/mt5/requirements.txt` — official Windows-only MetaTrader5 SDK requirement, no paid API.
- `bridge/mt5/test_bridge.py` — mocked collector, validation/redaction/retry tests.
- `bridge/mt5/.gitignore` — excludes local environments, bytecode and credential JSON files.
- `tests/Feature/Mt5LiveBridgeTest.php` — secure HTTP/credential/visibility/isolation/provisioning tests.
- `docs/MT5_WINDOWS_BRIDGE_SETUP.md` — owner-controlled Beta and Windows setup, protocol, operation and rollback guidance.
- `docs/MT5_FINAL_AUDIT.md` — this report.
