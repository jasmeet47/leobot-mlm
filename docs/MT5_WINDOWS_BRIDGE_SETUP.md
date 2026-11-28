# LumiFlowOn MT5 read-only bridge — Beta setup

For the checked, pinned Windows installer command, see [MT5_WINDOWS_ONE_COMMAND.md](MT5_WINDOWS_ONE_COMMAND.md). The private Beta provisioning file and genuine investor credentials are still required.

## Scope and approval boundary

Prepared on `feature/mt5-readonly-bridge-20261128`. The owner subsequently approved deployment to Beta and Production with display OFF; see [current deployment status](MT5_DEPLOYMENT_STATUS.md). No activation, purchase or real broker connection has been performed. Windows/investor acceptance and display activation still need owner-supervised setup. The existing Demo service/database must not be targeted.

The existing Render Linux PHP 8.3/Apache service cannot run the Windows MetaTrader5 SDK. A Windows PC running the broker's official MT5 terminal collects read-only data and sends signed HTTPS snapshots to Laravel. There is no paid API, VPS requirement, inbound Windows port or order interface. The Windows PC, terminal and bridge must stay running. Render Free cold starts and sleep can delay sync; 5-second polling is not an uptime guarantee.

## Audit and reused components

- Existing `mt5_display_settings` singleton and global toggle reused. Existing `/admin/mt5/view` and `/member/mt5` remain legacy placeholder/status interfaces; use the new canonical UI/API below for the real bridge.
- Existing `auth`, `account.not_blocked`, `admin` middleware, web sessions, CSRF, Laravel Crypt, no-store responses, navy/gold branding and admin navigation reused.
- No broker SDK, credentials, live account storage or MT5 bridge existed in the checked-in implementation.
- New storage is only `mt5_accounts`, `mt5_snapshots`, `mt5_bridge_nonces`, `mt5_admin_audits`, plus `mt5_display_settings.selected_account_id`.
- The additive migration resets the MT5 display OFF and clears selection. It never seeds trading values or writes financial tables. Only the explicitly approved targeted MT5 migration may be applied to Production; do not run unrelated pending migrations.
- Repository migrations and Docker/deployment files were audited. Only the disposable local database was inspected/migrated; remote Production/Demo schemas and settings were not accessed.

## After owner approval: Beta Laravel preparation

1. Deploy the reviewed branch to **the isolated Beta service only**. Confirm the Beta database resource is `dpg-dbfg8n7avr4c73e23vog`, never the Live database `dpg-db061ugu01pc7390ooig`. Keep existing financial gates unchanged/OFF on Beta.
2. Keep `APP_DEBUG=false`, a stable secret `APP_KEY`, HTTPS `APP_URL` equal to the Beta origin, and `LUMIFLOWON_RELEASE_STAGE=beta`. Do not print secrets or place them in Git/chat. Use the deployed migration command only after verifying the target database identity.
3. Run `php artisan migrate --force --no-interaction` against that Beta database only. This module has no queue-worker, scheduler, subscription or paid dependency requirement.
4. TLS terminators: `MT5_TRUSTED_PROXY_CIDRS` is empty by default. If Apache sees HTTP behind Render's HTTPS terminator, the owner must identify and configure **only the actual trusted immediate ingress proxy IP/CIDR**. Do not use `0.0.0.0/0` or `::/0`. HTTPS is accepted directly, or from an explicitly trusted proxy with exactly `X-Forwarded-Proto: https`. Merely spoofing this header is rejected. Keep the public origin and certificates valid.
5. Open **Admin → MT5 Live Trading Display** (`/admin/mt5-live`). Add a display name, account login, broker server, and **investor/read-only password**. Defaults are Hidden, disconnected and global OFF. Login and password inputs are blank when editing; blank means keep existing values. Changed credentials/server clear the snapshot and require a new test.
6. Choose visible fields and refresh interval (5/10/15/30/60 seconds). Never use a trading/master password. No order/deposit/withdrawal controls exist.

## Private connector provisioning (no token in HTML)

**Beta Admin download is now available:** follow [MT5_BETA_PRIVATE_CONNECTOR_DOWNLOAD.md](MT5_BETA_PRIVATE_CONNECTOR_DOWNLOAD.md). This uses the same owner-authorized CLI implementation behind an authenticated, single-use attachment download. The CLI procedure below remains the server-side alternative.

On the authorized Beta shell, or an owner-controlled Laravel checkout securely configured for **only the Beta database with the same Beta APP_KEY**, run:

```bash
php artisan mt5:provision ACCOUNT_ROW_ID --owner-id=ACTIVE_ADMIN_NUMERIC_ID --output=/secure/private/new-bridge.json
```

The destination directory must already exist, be outside the application/public tree and owner-controlled. An existing output file is never overwritten. The command requires local/testing environment or explicit Beta release stage; Production provisioning now requires the explicit `--production-approved` owner-confirmation flag and the exact Live database identity (and the Live service identity when running on Render). The flag alone cannot override a wrong database/service. Do not use it until the owner has approved Production provisioning after Beta investor-session acceptance. Its stdout does not contain the token. It writes a new 0600 private JSON file containing only the HTTPS origin, connector UUID, random secret and terminal path. No investor password is stored in that JSON file.

If Render Free does not offer a shell/job, use the owner-controlled local checkout configured for the isolated Beta database via secure environment settings; do not upgrade/purchase a plan just for provisioning. The owner must have authorized network access to that Beta DB. Never copy Production DB credentials or change the APP_KEY to make this command run.

Transfer the file to the Windows owner over an approved private channel. Never put it in a URL, Git, chat, email body, logs, web root or screenshot. Remove the server-side transfer copy after successful private delivery. Re-running provisioning to a **new** file revokes the previous connector UUID/secret and clears its cached data. On compromise: Disconnect, global OFF, then rotate and deliver a new file.

## Windows PC (free local testing)

1. Install the broker's official 64-bit MT5 terminal and a supported 64-bit Python version for which the official `MetaTrader5` wheel is available. Use a broker **demo trading account's investor password** for the first test; do not fund a real account.
2. Use a dedicated MT5 terminal/account instance for each configured account. Do not simultaneously point multiple bridge processes at the same terminal executable/data directory: the MT5 process can switch sessions. Multiple accounts use separate provisioning files and terminal instances.
3. Copy `bridge.py` and `requirements.txt` from `bridge/mt5` to a private directory on the PC. Create a virtual environment:

```powershell
py -m venv .venv
.\.venv\Scripts\python.exe -m pip install -r requirements.txt
```

4. Store the provisioning file outside shared/synced folders. Restrict access to your Windows user (adjust paths/user for your machine):

```powershell
icacls "C:\PrivateMT5\bridge.json" /inheritance:r /grant:r "$($env:USERNAME):F"
```

5. Set the file's `terminal_path` to that account's `terminal64.exe`. Keep origin/connector secret unchanged. Never add the investor password to the file.
6. Keep the PC clock synchronized (NTP). Start:

```powershell
.\.venv\Scripts\python.exe bridge.py --config "C:\PrivateMT5\bridge.json"
```

7. In Admin click **Test Connection**. The process polls `/api/mt5-bridge/control`, fetches the encrypted-at-rest credentials over authenticated TLS, explicitly logs in and checks account identity and `account_info().trade_allowed is False` before reading and again before sending. Master/trading-enabled access is rejected. Turning off AutoTrading alone is not proof of investor access. Test results expire after two minutes if no response; Connect requires a passed read-only test within five minutes.
8. After a pass, click Connect. Select that account, choose Public or Members Only, then save global ON **only with owner approval**. These are setup controls, not financial activation.
9. Disconnect stops snapshot acceptance and asks the bridge to stop its MT5 SDK connection at the next poll. It does not close positions or change the broker account. Ctrl+C stops the local process. Task Scheduler may keep this same command running under the authorized Windows user; do not expose the token in task arguments.

## Trust boundary / what is actually verified

Laravel authenticates the particular owner-provisioned bridge and validates signed identity digests, timestamps, schema, sequence and read-only assertions. The Windows collector checks terminal permissions. Laravel does not independently log in to a broker, and a compromised Windows host/token could forge a snapshot. `trade_allowed=False` verifies the terminal session currently cannot trade; by itself it cannot distinguish an investor password from a master password on a broker-disabled account. The owner must obtain genuine investor credentials and control the machine. No live broker/investor-role certification is claimed by automated Linux tests. Broker/terminal-native private logs are outside this Laravel module; do not publish them.

## Display and security protocol

- Admin UI: `/admin/mt5-live`; selected-account UI: `/mt5-live`; safe display API: `/mt5-live/data`. Hidden or global OFF returns 404. Members Only requires a current active, unblocked, nondeleted session. Public requires an explicit admin selection and ON. Passwords, connector secrets, identity digests and full login values are not returned in display data. Rendering uses text nodes for untrusted labels/symbols, not HTML insertion.
- Every metric and each position/history column (including SL, TP, direction and prices) can be hidden independently. Group checkboxes control whether positions/history appear at all. Snapshots store only the latest account data, at most 500 positions and 1,000 closed deals; changing account selection never mixes accounts.
- Connected means an accepted read-only snapshot whose capture time is recent. A snapshot older than `max(15, refresh_seconds × 3)` seconds is Stale even if its HTTP delivery was recent. Explicit failures/disconnects show Disconnected; any retained values are labelled cached, never live. A display fetch error clears the visible values. No zero-value samples are inserted when no data exists.
- Trade history is closing **deals**, not reconstructed position P/L: latest 1,000 within 90 days. Buy/Sell is the deal execution direction. Daily/weekly/monthly realized trading totals use UTC deal timestamps; week starts Monday. Trading profit + swap + commission + fee are included, including charges booked on opening deals; balance/deposit/withdrawal/non-trade deals are excluded. These are informational broker-account figures, not member income or distribution inputs. No currency-to-USDT conversion is performed.
- Stateless POST endpoints: `/api/mt5-bridge/control`, `/snapshot`, `/failure`. No other action is supported.
- Headers: `X-MT5-Key` (UUID), `X-MT5-Time` (10-digit Unix seconds), `X-MT5-Nonce` (fresh 64 lower-case hex chars), `X-MT5-Signature` (HMAC-SHA256 hex).
- Signed bytes: `POST + "\n" + path + "\n" + time + "\n" + nonce + "\n" + sha256(raw_JSON_body)`. Secret is the literal hex string encoded as UTF-8, not decoded to bytes. Query strings and redirects are rejected. TLS certificate verification is never disabled.
- Clock skew ≤60s for requests; captured snapshots must be within previous 60s / next 5s. New account sequence must strictly increase. Concurrent/replayed sequences are rejected under the account row lock. After an uncertain HTTP result the bridge polls control again and recollects rather than resending a stale nonce.
- At most 120 requests/minute per source IP (or authenticated guard identity when present), isolated throttle prefix; each bridge normally uses two requests per interval. At 5s this is 24/minute/account. Use slower intervals for multiple accounts behind one IP. Payload limit 512 KiB; configure corresponding upstream limits if needed.
- Polling is the heartbeat; explicit failure codes are allowlisted. Retry uses bounded exponential backoff (up to 60s) with fresh signed requests. No sensitive exception bodies/SDK tuples are logged by the bridge.
- Nonces expire after five minutes and are purged by incoming authenticated traffic. MT5 admin audit events record action, actor ID, account row ID and time only, never secrets. Apply the owner's normal audit-retention policy; no financial history cleanup is involved.

## Rollback and limitations

Do not roll back or deploy without owner approval. First global OFF and Disconnect. Revert the branch/application version if necessary. The migration's `down()` drops only new MT5 tables and its selected-account column; it destroys MT5-only cache/audit history, so run it only on a disposable Beta database after owner approval. It does not restore a previously enabled legacy toggle.

A real Windows terminal, genuine investor login, trusted proxy settings and a full HTTPS round trip still need an owner-supervised Beta acceptance test. Local tests use disposable records/mocked SDK data explicitly, not an actual trading feed. No paid services were purchased.

## Owner-approved Production provisioning follow-up

After the Beta Windows/investor acceptance test and explicit owner approval to configure a Production bridge, the authorized owner may run the same command on the identified Live service with `--production-approved`. Keep the output outside the application, transfer it privately, and keep global OFF until the owner approves a verified connection. This release does not create any Production token or connect to MT5 automatically. Never change a Production release stage to Beta to bypass the guard.
