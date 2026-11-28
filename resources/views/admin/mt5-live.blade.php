<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>MT5 Live Trading Display · LumiFlowOn</title>@include('partials.lumiflowon-financial-theme')<style>body{margin:0;padding:20px;font:15px/1.6 system-ui}main{max-width:1150px;margin:auto}.mt5-card{background:#101b2e;border:1px solid #40516b;border-radius:14px;padding:24px;margin:20px 0}.mt5-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:16px}label{display:block}input:not([type=checkbox]),select{box-sizing:border-box;width:100%;padding:10px;font:inherit}button{padding:10px 18px;margin:8px 4px 8px 0}.mt5-checks{display:flex;gap:16px;flex-wrap:wrap}code{overflow-wrap:anywhere}summary{cursor:pointer;color:#e9c583}</style></head><body>@include('partials.lumiflowon-financial-nav')<main><h1>MT5 Live Trading Display</h1><p>Read-only display only. No wallet, staking or income settlement integration. MT5 passwords and connector secrets never appear in this HTML. Authorized Beta connector files are private attachments.</p>
<form class="mt5-card" method="post" action="{{ route('admin.mt5-live.select') }}">@csrf<h2>Website Display</h2><label>Global status<select name="enabled"><option value="0" @selected(!$settings->enabled)>OFF</option><option value="1" @selected($settings->enabled)>ON</option></select></label><label>Displayed account<select name="selected_account_id"><option value="">None</option>@foreach($accounts as $a)<option value="{{ $a->id }}" @selected($settings->selected_account_id===$a->id)>{{ $a->display_name }}</option>@endforeach</select></label><button>Save Display Settings</button><a href="{{ route('mt5-live') }}">Open Website Display</a></form>
@foreach($accounts as $account)<article class="mt5-card"><h2>{{ $account->display_name }} · <span data-mt5-status="{{ $account->id }}">{{ ucfirst($account->connection_status) }}</span></h2><p>Account ID {{ $account->id }} · Login •••••••• · Test: <span data-mt5-test="{{ $account->id }}">{{ $account->test_status }}</span></p><p>Last successful sync: <span data-mt5-sync="{{ $account->id }}">{{ $account->last_synced_at ?? 'Never' }}</span> UTC · Heartbeat: <span data-mt5-heartbeat="{{ $account->id }}">{{ $account->last_seen_at ?? 'Never' }}</span> UTC</p>@if($account->last_error)<p>Bridge status: {{ str_replace('_',' ',$account->last_error) }}</p>@endif
<form method="post" action="{{ route('admin.mt5-live.control',$account->id) }}">@csrf<button name="action" value="test">Test Connection</button><button name="action" value="connect" data-mt5-connect="{{ $account->id }}" @disabled(!($account->can_connect ?? false))>Connect</button><button name="action" value="disconnect">Disconnect</button></form>@if($betaDownloadAllowed ?? false)<form method="post" action="{{ route('admin.mt5-live.beta-download',$account->id) }}">@csrf<input type="hidden" name="download_key" value="{{ $downloadKeys[$account->id] }}"><label><input type="checkbox" name="replace_connector_confirmed" value="1" required> I authorize a private Beta connector file. This replaces the old connector for this account and disconnects it.</label><button type="submit">Download Private Beta Connector JSON</button><p>Save privately on your Windows PC. Never paste or share its contents. A failed/cancelled download requires reloading this page before retrying.</p></form>@endif<p>First start the Windows bridge using the current private JSON. Then click Test Connection. Connect becomes available only after Test PASS; a recent heartbeat alone is not proof of an MT5 login.</p><details><summary>Edit Settings</summary>@include('admin.mt5-settings-form',['editing'=>$account])</details></article>@endforeach
<section class="mt5-card"><h2>Add MT5 Read-Only Account</h2>@include('admin.mt5-settings-form',['editing'=>null])</section><p>On Beta, use the account’s Download Private Beta Connector JSON button. Otherwise use the documented owner-only CLI command. Tokens are written to a private file, never shown in HTML. Test Connection needs the Windows process running. Status updates automatically without reloading your form.</p></main><script>
(() => {
    async function poll() {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(@json(route('admin.mt5-live.status')), {
                credentials: 'same-origin', cache: 'no-store',
                headers: {Accept: 'application/json'}, signal: controller.signal
            });
            if (!response.ok) throw new Error('unavailable');
            const payload = await response.json();
            for (const account of payload.accounts) {
                const connect = document.querySelector('[data-mt5-connect="' + account.id + '"]');
                if (connect) connect.disabled = !account.can_connect;
                const values = {status: account.status, test: account.test_status,
                    sync: account.last_synced_at ?? 'Never', heartbeat: account.last_seen_at ?? 'Never'};
                for (const [field, value] of Object.entries(values)) {
                    const node = document.querySelector('[data-mt5-' + field + '="' + account.id + '"]');
                    if (node) node.textContent = value;
                }
            }
        } catch (error) {
            document.querySelectorAll('[data-mt5-status]').forEach(node => node.textContent = 'Unavailable');
        } finally {
            clearTimeout(timeout);
            setTimeout(poll, 5000);
        }
    }
    setTimeout(poll, 5000);
})();
</script></body></html>
