@if(\Illuminate\Support\Facades\Schema::hasTable('copy_brokers'))
@php
 $copyCards=\Illuminate\Support\Facades\DB::table('copy_brokers')->orderBy('id')->get(['id','name','enabled','ib_policy','adapter_key']);
 $copyGlobal=\Illuminate\Support\Facades\DB::table('copy_trading_settings')->where('id',1)->first();
@endphp
<section id="copy-broker-cards" aria-label="Copy Trading brokers"><h2>Multi-Broker Copy Trading</h2><p class="muted">Funds stay with your broker. Live broker integrations are unavailable pending verified authorization.</p><div class="grid">
@foreach($copyCards as $copyCard)<article class="card"><h3>{{ $copyCard->name }}</h3><p>{{ $copyCard->enabled && $copyGlobal?->enabled ? 'Configured' : 'OFF' }} · {{ ($copyGlobal?->mandatory_ib || $copyCard->ib_policy==='required') ? 'Company IB required' : 'Ownership verification required' }}</p><p>{{ $copyCard->adapter_key==='sandbox_mt5' ? 'Sandbox only · simulated execution' : 'Native API not connected' }}</p><a class="action" href="{{ route('member.copy-trading') }}#broker-{{ $copyCard->id }}">View Copy Trading</a></article>@endforeach
</div></section>
@endif