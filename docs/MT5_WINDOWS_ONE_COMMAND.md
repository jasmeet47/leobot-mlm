# Windows MT5 Beta — one-command installer

This is an owner-run Windows setup package, not a Laravel deployment. No Demo/Production configuration, financial data or public-display toggle is modified. The existing Production display remains OFF. The request's phrase “keep public Live Trading Display on until verified” is not used to enable Production: its explicit “do not modify Production configuration” restriction is preserved.

## Two prerequisites (never paste credentials in chat)

1. Save the genuine **investor/read-only** login/password/server in the isolated [Beta Admin](https://lumiflowon-beta.onrender.com/admin/mt5-live). Use a broker demo trading account, not real deposited funds. Do not confuse that broker demo account with the existing LumiFlowOn Demo service, which is untouched.
2. Obtain the authorized **Beta connector JSON** with the new **Download Private Beta Connector JSON** button on the saved Beta account card: [exact procedure](MT5_BETA_PRIVATE_CONNECTOR_DOWNLOAD.md). The owner CLI alternative remains documented in [MT5_WINDOWS_BRIDGE_SETUP.md](MT5_WINDOWS_BRIDGE_SETUP.md). The JSON contains a connector secret, not the investor password. A new/local random token cannot authenticate to Laravel; the file must belong to a provisioned Beta account. The installer cannot invent this file or grant itself administrator permission.

Install the broker's official, signed 64-bit MT5 terminal if it is not installed. The broker/terminal is not auto-downloaded from an unknown source. Stop any previous bridge for this same account before rerunning setup. Use a dedicated terminal instance; an existing terminal session may switch to the configured demo investor account when the administrator requests the test, without modifying positions.

## Single paste into ordinary Windows PowerShell

Do not run as Administrator. The command verifies the installer checksum before execution. ExecutionPolicy Bypass applies only to the new PowerShell process; it does not call Set-ExecutionPolicy or change a machine-wide policy. Organizational application-control/GPO restrictions are not bypassed; ask the Windows owner/IT for an approved deployment if those restrictions block it.

```powershell
& { $ErrorActionPreference='Stop'; [Net.ServicePointManager]::SecurityProtocol=[Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12; $r='b25a5f62a8b5c48f9ea3c7172452c6633c3b99c3'; $f=Join-Path $env:TEMP ('LumiFlowOn-MT5-'+[guid]::NewGuid().ToString()+'.ps1'); try { Invoke-WebRequest -UseBasicParsing -Uri "https://raw.githubusercontent.com/jasmeet47/leobot-mlm/$r/bridge/mt5/Setup-Mt5Beta.ps1" -OutFile $f -MaximumRedirection 0; if((Get-FileHash -LiteralPath $f -Algorithm SHA256).Hash -ne 'ef9b63a638dccfb7fc35524b90b47e1642b6f98e64e826fd59ee211352e92702'){throw 'Installer checksum mismatch'}; & powershell.exe -NoProfile -STA -ExecutionPolicy Bypass -File $f -SourceRevision $r; if($LASTEXITCODE -ne 0){throw 'Beta setup stopped; check the safe step message'} } finally { Remove-Item -LiteralPath $f -Force -ErrorAction SilentlyContinue } }
```

Immutable source commit: `b25a5f62a8b5c48f9ea3c7172452c6633c3b99c3`.
Installer SHA256: `ef9b63a638dccfb7fc35524b90b47e1642b6f98e64e826fd59ee211352e92702`.

The script opens a private-file picker if no saved config exists. Select the authorized Beta connector JSON, **never a Production config**. It rejects any other origin or extra credential fields. Its private destination is `%LOCALAPPDATA%\LumiFlowOn\MT5Beta`, protected by Windows ACLs for the current user and SYSTEM. The imported source JSON is also protected; no token is printed.

It detects a configured/running/installed `terminal64.exe`, including common installation folders and uninstall registry entries. If ambiguous/missing, choose the dedicated broker-demo terminal. A valid MetaQuotes Authenticode signature is required. Broker-signed/untrusted/unsigned executables are not silently run; obtain an official MetaQuotes-signed terminal if signature validation fails.

A supported 64-bit Python 3.11–3.13 is reused. If absent, official free Python 3.13 is installed for the current user through winget. If winget is unavailable, install Microsoft's App Installer/winget or a supported 64-bit Python first and rerun; the script fails safely rather than executing an unverified installer. A private virtual environment installs the shipped requirements with `MetaTrader5==5.0.6231` constraints from official PyPI, binary wheels only, with TLS verification. Official Windows cp311/cp312/cp313 wheels for that version were checked while preparing this package.

Every downloaded bridge payload is verified against the installer's embedded SHA256 manifest and immutable Git revision. The launcher starts Python in isolated mode and calls the actual shipped `bridge.py`; it does not substitute a fake connector or trading feed.

## Connection test, heartbeat and genuine data

The command opens Beta Admin and keeps the foreground bridge running:

1. The first successful signed HTTPS control request prints **Beta HTTPS authentication/heartbeat accepted**. This verifies only Beta transport/token authentication, **not** a successful MT5 login.
2. In the opened Beta Admin, click **Test Connection**. Existing RBAC intentionally requires this administrator action; the local connector cannot change global settings or start a test using an invented endpoint.
3. The actual MT5 collector explicitly logs in with the server-stored investor credentials, checks exact login/server and `trade_allowed is False` before and after reading account/position/history data, and sends a fresh signed snapshot. Trading-enabled sessions are rejected; no order test is performed.
4. **Read-only MT5 snapshot accepted by Beta** is printed only after the SDK collection and a successful server acknowledgement. Only UTC acknowledgement time and record counts are printed, not passwords/tokens/login numbers or account balance values. Counts can legitimately be zero; zero trades do not make an account fake. No sample trading data is seeded.
5. Compare actual balance/equity/positions/history privately with the terminal. Beta Admin should show Test PASS, a recent successful sync, and a heartbeat. Click **Connect** in Beta after verification. For a browser comparison, the authorized owner can select Members Only and enable the isolated Beta display; the script itself does not do this. Production settings remain unchanged/OFF.
6. Every control poll is a heartbeat; safe status text is rate-limited to once/minute. Snapshot acknowledgements are printed when genuine data is accepted. Retry/backoff and nonce/sequence handling are provided by the existing bridge. Keep the console/PC/terminal running; Ctrl+C stops it and cached data will become stale.

A successful heartbeat alone is not proof of trading data. The trusted bridge checks terminal session permissions; it cannot independently certify investor-password type on a broker-disabled account or protect against an already compromised Windows host. Obtain genuine investor credentials and keep the provisioning file private.

Keep Windows date/time automatic. Signed requests reject excessive clock skew. TLS proxy CIDRs on Beta must already be correctly configured according to the main guide; this installer deliberately does not change server configuration. Render Free sleep/cold start may produce initial failures. Confirm the stage/transport status in the private Beta Admin rather than printing request/response bodies.

## Verified here / still pending

- PowerShell source syntax parsed successfully using the official checksum-verified PowerShell parser on Linux; the script uses Windows PowerShell 5.1-compatible syntax.
- 8 Python tests passed: existing collection/read-only checks, deposit exclusion, redacted retry logs, Beta-only origin, safe heartbeat/snapshot messages, allowed endpoint list and the actual shipped payload checksums.
- The immutable public installer download and digest are checked before delivery.
- No installer was executed on the owner's Windows PC, no real SDK/broker login was performed, no connector secret was generated or exposed, and no server display setting was changed by this task. Actual Windows ACL/winget/terminal execution and broker acceptance must be tested on that PC.

Windows preflight now separates platform, folder creation and permissions failures. Existing ownership is preserved while restricting access to the current user and SYSTEM. If setup fails, report only the safe stage, exception type and installer line. Do not share connector JSON. Windows runtime verification remains pending until run on the owner PC.

PrivilegeNotHeldException at private folder permissions: the installer now uses a fresh access-only security descriptor and the Windows .NET SetAccessControl method, avoiding PowerShell Set-Acl owner/group persistence. Current-user and SYSTEM-only access remains enforced; do not disable ACL protection or run elevated as a workaround. Reuse the existing authorized Beta JSON. Actual Windows runtime verification is still required.
