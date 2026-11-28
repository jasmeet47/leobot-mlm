# Authorized private Beta connector JSON — Admin download

## What changed

The original Admin Panel had no connector-file download button; it had only owner CLI provisioning. This follow-up adds the missing download function **only on the identified isolated Beta service/database/origin**. It reuses the existing `mt5:provision` command, not a dummy token generator. Production/Demo configuration and financial data are not changed or deployed by this work.

## Exact browser procedure

1. Open **https://lumiflowon-beta.onrender.com/admin/mt5-live** and log in with an authorized active **Beta Admin** account. A normal member/company referral account is not an administrator.
2. Under **Add MT5 Read-Only Account**, enter a display name, genuine MT5 login, exact broker server and genuine investor/read-only password. For initial acceptance use a broker demo trading account; do not fund a real account. Keep Visibility **Hidden** and Global status **OFF**. Click **Save Settings**. The password stays encrypted on the server; do not enter it in chat or the local connector JSON.
3. In that saved account's card, check: **I authorize a private Beta connector file. This replaces the old connector for this account and disconnects it.** If a connector already exists, this intentionally revokes it and clears its cached MT5 snapshot; it does not touch trading positions or financial records.
4. Click exactly **Download Private Beta Connector JSON**.
5. Save the attachment named **LumiFlowOn-MT5-Beta-connector.json** privately on your Windows PC. It contains the provisioned Beta connector UUID and signing secret, but **no MT5 investor password**. Do not open/copy its contents into chat, screenshots, cloud-sharing links, emails or public folders. There is no public temporary URL and no token in a query string or HTML.
6. The file is valid for the actual saved Beta account. Do not hand-write a token or edit the origin. The installer rejects Production files. If a download is cancelled/fails, reload the Admin page and repeat the explicit replacement confirmation; do not reuse the old submission.

If no saved account card appears, complete Save Settings first. If the button does not appear, confirm that you are on the Beta URL as an authorized admin; it is deliberately absent on Production, local or misidentified resources. Do not change a Production environment to Beta to reveal it.

## Secure behavior

- Hosting identity checks require the exact Beta Render service, Beta release stage, HTTPS Beta APP_URL, PostgreSQL and exact Beta database resource hostname.
- Existing RBAC, blocked-account checks, web CSRF, isolated rate limit and per-session request lock protect the POST. A session-bound, account-specific, single-use request key prevents duplicate submissions from rotating the connector again.
- Backend uses the existing owner-authorized command. Its private output is created in a random 0700 temporary directory with a 0600 file, streamed as an attachment with no-store/private/no-cache/nosniff headers, then deleted. Shutdown cleanup covers abandoned response handling. The signing secret remains encrypted in the MT5 account record; no secret is flashed or printed to logs/HTML.
- Successful provisioning records the existing safe `connector_rotated` audit event, disconnects that MT5 connector, clears its MT5-only cache and revokes its previous UUID/secret. It does not turn any display ON, log in to a broker, touch Demo/Production, modify account roles or call wallets/deposits/withdrawals/settlement.
- Do not treat downloading a file as a verified MT5 login. Actual terminal identity/read-only capability and fresh snapshots must still pass the Windows bridge checks.

## Single-command Windows continuation

If the old installer file-selection dialog is still open, simply choose the newly downloaded private JSON. Otherwise rerun the exact pinned, checksum-verified command from [MT5_WINDOWS_ONE_COMMAND.md](MT5_WINDOWS_ONE_COMMAND.md). It will reuse the private installation and prompt for the authorized file when no saved config exists. The code does not need to be redeployed to Production for this.

After the first successful signed heartbeat, click **Test Connection** on the **Beta** account card. After a successful read-only snapshot and comparison with your MT5 terminal, click **Connect** in Beta. Production Live Trading Display stays OFF/unchanged. The local script cannot authorize or enable Production display settings.
