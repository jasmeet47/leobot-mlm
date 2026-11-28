# Owner-approved MT5 deployment — 28 November 2026 (IST)

The owner's follow-up instruction authorized Beta deployment followed by Production. This supersedes the earlier Beta-only deployment restriction, **not** the read-only boundary or the need to verify a genuine investor connection before activation.

## Released application

- Application commit: `74d74d2d99a978d9cd11a7db2e75c80cfdd1d914`.
- Development branch: `feature/mt5-readonly-bridge-20261128`; no merge was performed.
- CI review ref: `release/mt5-readonly-review-20261128` (same application commit).
- GitHub run `46157235012`: **746 passed, 5,149 assertions, zero failures/errors/skips**. Security audit passed.
- Windows collector tests: 5 passed using mocked SDK data; real Windows/broker acceptance is still pending.
- Final Beta deploy: `dep-dc5ene7f3r2c73ejt4bg`, live.
- Final Production deploy: `dep-dc5eoke1egvs73bmbqe0`, live.

## Schema / runtime state

Only the approved MT5 migration `2026_11_28_133414_create_mt5_readonly_bridge_tables` was applied to Live, in a transaction guarded by the exact Live service/database identity and expected prior application commit. Its migration record was recorded normally. The job `job-dc5elk49v7es73a9ulh0` succeeded. It did not run other financial migrations.

Beta uses its existing identity-guarded Beta startup/migration routine. The Demo service and database were not accessed or changed.

- Global display: **OFF**.
- Selected MT5 account: **none**.
- No Production connector token was generated.
- No investor login, bridge connection, snapshot, wallet credit or income distribution was performed by this deployment.
- No domain binding, account role, financial setting or financial logic was changed.
- No paid service or upgrade was purchased.
- Admin URL: `https://www.lumiflowon.com/admin/mt5-live` (unauthenticated HTTP 302 as expected).
- Public display URL: `https://www.lumiflowon.com/mt5-live` (HTTP 404 while OFF, as expected).

## Production verification

The initial deployed module passed read-only admin rendering, schema, RBAC and OFF-state verification (`job-dc5emkc9v7es73aa2n7g`). The final release verifier `job-dc5eous9v7es73aabadg` also succeeded: deployed commit identity, MT5 schema/migration record, authenticated admin route protection, complete admin form rendering and default OFF/unselected state all passed. The verifier ran in a read-only database transaction and performed no broker login or wallet action.

## Next owner setup (not yet activated)

Use [the Windows/Beta guide](MT5_WINDOWS_BRIDGE_SETUP.md). Obtain genuine investor/read-only credentials, test on a broker demo trading account through the isolated Beta service, configure only the actual trusted ingress proxy CIDRs if required, and keep the PC/terminal/bridge running. Neither a successful deployment nor mocked tests certify a live broker connection.

Production token provisioning now supports the explicit owner flag `--production-approved`, requires the exact Live database identity and (on Render) the Live service identity, plus an active admin and a new private output file. The flag cannot override a wrong resource identity. Do not create/deliver a Production token or turn the display ON until the owner has approved that setup after the investor-session acceptance test. No token or password is shown in HTML/logs/chat.
