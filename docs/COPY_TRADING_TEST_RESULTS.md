# Copy Trading V1.1 — final review and sandbox evidence

Branch: `review/multi-broker-copy-trading-20261203`
Starting commit: `c77db9c`
Review date: 3 December 2026 (Asia/Kolkata)
Budget: USD 0 — no purchases or paid services used.

| Required result | Actual result |
|---|---|
| FULL_TESTS | PASS — 825 tests / 5495 assertions |
| COPY_MODULE_TESTS | PASS — 62 tests / 234 assertions |
| CODE_REVIEW_READY | YES |
| SANDBOX_READY | YES — fresh disposable PostgreSQL and synthetic local/testing simulation only |
| BROKER_NATIVE_READY | NO |
| LIVE_READY | NO |
| PRODUCTION_READY | NO |

Only `127.0.0.1:5433/leobot_financial_disposable` was used. The physical database guard ran before test setup. No Render API/deployment, paid service, Demo access/modification, Production change, live database access, broker order or merge into main occurred. Native adapters remain unavailable; native and live fills were never simulated as successful.

## Actual audit and test evidence

- The five starting-code regression failures are retained in the local baseline evidence. V1.1 fixes old-entry replay across Stop/OFF and restart, close-before-open delivery, ignored account intent, saved master/mode selection and per-account jurisdiction display. See [audit details](COPY_TRADING_REVIEW.md).
- Multi-account HTTP/DOM tests use deliberately different account/subscription IDs, a pending account, different verified countries and a foreign member. Strategy, mode, consent policy hash, account ID, action URL and dashboard anchor remain scoped to the correct owner/account.
- Negative-test assertions are no longer swallowed by their expected-exception handler.
- Global ON/OFF, mandatory IB precedence, broker/master controls, independent two-admin approval, ownership/expiry/source binding, consent, jurisdiction, risk caps and emergency pause are enforced server-side.
- Independent worker tests prove duplicate execution creates one simulated order; Global OFF and Member Stop committed ahead of waiting workers prevent new entries.
- Actual crash test: a tagged local worker reached the position-insert trigger **after sandbox order insertion but before commit**. The worker was killed; only its matching disposable PostgreSQL backend was terminated. Order, position and operation attempt writes rolled back. Two recovery workers then produced exactly one order/position. No real broker was involved.
- Lost acknowledgement tests reconcile an already-existing simulated result before retry. Close-before-open cancels an absent entry; a known prior fill can still be reconciled and closed after OFF/Stop without a new open submission.
- Direct sandbox execution refuses production environments. Stale/future/unlabelled heartbeat, stale signal TTL, unavailable adapter, placeholder fees, conflicting signals, mismatched intents and expired/rejected IB/ownership fail closed.
- Source comparison against `c77db9c` found no changes to wallet, staking/profit sharing, generation, Magic, deposit, withdrawal, existing split policy or read-only MT5 core files. Runtime isolation checks compare **29 legacy financial/settings tables plus member balances/state** before and after sandbox open/close/stop. Existing 67/30/3 and other recorded financial policies were not altered.
- Formatter and frontend build passed. npm audit reported 0 vulnerabilities. No dependency declaration or lockfile was changed. The existing optional fontaine fallback warning remains non-blocking.

## Responsive checks and captures

Seven actual authenticated Laravel responses/captures at desktop 1440 px and mobile 390 px passed: member, admin, dashboard and expanded consent forms. No document overflow or JavaScript errors. Browser checks also validate two distinct account/subscription bindings in the rendered forms. Only synthetic sandbox fixture data is shown.

- [Member desktop](/workspace/artifacts/copy-trading-v11/member-desktop.png)
- [Member mobile](/workspace/artifacts/copy-trading-v11/member-mobile.png)
- [Admin desktop](/workspace/artifacts/copy-trading-v11/admin-desktop.png)
- [Admin mobile](/workspace/artifacts/copy-trading-v11/admin-mobile.png)
- [Dashboard mobile](/workspace/artifacts/copy-trading-v11/dashboard-mobile.png)
- [Expanded consent desktop](/workspace/artifacts/copy-trading-v11/consent-desktop.png)
- [Expanded consent mobile](/workspace/artifacts/copy-trading-v11/consent-mobile.png)
- [Browser assertions](/workspace/artifacts/copy-trading-v11/browser-results.json)

## API, regulatory and technical readiness

No actual native broker authentication, IB API verification, broker-native subscription, external broker reconciliation or MT5 terminal execution was tested or claimed. Exness, RoboForex, IC Markets and additional broker API/product compatibility remain NOT VERIFIED. Company partner/strategy IDs, official partner records, trade-only credentials, product agreements, jurisdiction/licensing review and real broker E2E evidence are missing. Simulator open/full-close behavior, USD-only metrics and fixed 0.01 steps are not sufficient for production. The unreleased review migration is tested on fresh disposable schema only; a data-preserving upgrade/backfill plan remains a rollout blocker.

The Draft PR is review-only and targets the unchanged pre-Copy-Trading base branch `release/restaking-live-20261202` (base commit `09c265f7a968d46438b1ba2534681525ae3fa0ed`). This keeps the complete module diff reviewable without merging into main or triggering a Render deployment. The PR URL and exact verified commit are supplied in the final report. GitHub Actions may run its existing free public-repository checks; no CI configuration or paid runner was added.

## Exact V1.1 changed files (relative to c77db9c)

- `app/Http/Controllers/CopyTradingController.php`
- `app/Jobs/ProcessCopyTradingOperation.php`
- `app/Services/CopyTradingConfigService.php`
- `app/Services/CopyTradingExecutionService.php`
- `app/Services/CopyTradingService.php`
- `app/Services/SandboxCopyTradingAdapter.php`
- `config/copy_trading.php`
- `database/migrations/2026_12_03_023342_create_copy_trading_module_tables.php`
- `docs/COPY_TRADING_REVIEW.md`
- `docs/COPY_TRADING_TEST_RESULTS.md`
- `resources/views/member/copy-trading.blade.php`
- `resources/views/partials/copy-broker-cards.blade.php`
- `tests/Feature/CopyTradingConcurrencyTest.php`
- `tests/Feature/CopyTradingExecutionTest.php`
- `tests/Feature/CopyTradingV11Test.php`
- `tests/Support/CopyTradingFixtures.php`
- `tests/Support/copy-trading-worker.php`

## GitHub security check blocker

Draft PR #1: https://github.com/jasmeet47/leobot-mlm/pull/1

GitHub Actions run https://github.com/jasmeet47/leobot-mlm/actions/runs/47081857591 failed at **Audit PHP Dependencies** before CI tests ran. Laravel framework 13.40.0 is affected by GHSA-cq3g-fj94-c8p3 (empty array key validation bypass); the first fixed 13.x release is 13.43.0. Local test results above remain actual passes, but CI validation is NOT complete and CODE_REVIEW_READY=NO. SANDBOX_READY=YES applies only to isolated synthetic local tests.

A temporary proposed lockfile updates only laravel/framework to 13.43.0. It has not been applied: AGENTS.md line 27 explicitly requires owner approval for dependency changes. No audit exception or workflow bypass was added. After approval, install the patch, rerun all tests and obtain passing GitHub checks before declaring review readiness.
