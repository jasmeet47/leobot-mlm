<?php

namespace Tests\Feature;

use App\Services\CompanyCopyTradingService as Company;
use App\Services\CompanyMasterPublisher as Publisher;
use App\Services\CopyTradingConfigService as Settings;
use App\Services\CopyTradingExecutionService as Engine;
use App\Services\CopyTradingService as Copy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CopyTradingFixtures;
use Tests\TestCase;

final class CopyTradingV2Test extends TestCase
{
    use CopyTradingFixtures, RefreshDatabase;

    private function trade(string $action = 'open', array $extra = [], string $key = 'position-v2'): array
    {
        return $extra + ['action' => $action, 'position_key' => $key, 'symbol' => 'EURUSD', 'direction' => 'buy', 'master_lot' => '1', 'stop_loss' => '1.0', 'take_profit' => '1.2'];
    }

    private function execute(string $event, array $trade): string
    {
        return Engine::process(Engine::signal($this->copyAdmin, $this->masterId, $event, $trade)[0]);
    }

    private function restart(): void
    {
        Company::prepare($this->copyMember, $this->accountId);
        Copy::connect($this->copyMember, $this->subId);
        $d = $this->consentInput();
        $d['request_key'] = 'v2-restart-'.bin2hex(random_bytes(8));
        Copy::activate($this->copyMember, $this->subId, $d);
    }

    public function test_member_ui_has_one_click_start_and_no_trading_configuration(): void
    {
        $this->sandbox(false);
        $response = $this->actingAs($this->copyMember)->get(route('member.copy-trading'))->assertOk()->assertSee('START COPY TRADING')->assertSee('Pause Copy Trading')->assertSee('Stop Copy Trading')->assertSee('Profit/Loss: unavailable');
        foreach (['master_id', 'mode', 'fixed_lot', 'max_lot', 'daily_loss_percent'] as $field) {
            $response->assertDontSee('name="'.$field.'"', false);
        }
        $response = $this->post(route('member.copy-trading.prepare', $this->accountId), ['master_id' => $this->masterId, 'fixed_lot' => '99']);
        $response->assertSessionHasErrors('copy_trading');
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'max_lot' => '0.1']);
    }

    public function test_direct_service_member_policy_override_and_admin_endpoint_are_denied(): void
    {
        $this->sandbox(false);
        $r = $this->riskInput();
        $r['max_lot'] = '99';
        $this->failClosed(fn () => Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $r));
        $this->actingAs($this->copyMember)->post(route('admin.copy-trading.company'), $r + ['master_id' => $this->masterId, 'cross_broker' => true, 'slippage_bps' => '5'])->assertForbidden();
    }

    public function test_company_change_cancels_old_intent_and_requires_fresh_consent(): void
    {
        $this->sandbox();
        $op = Engine::signal($this->copyAdmin, $this->masterId, 'v2-before-policy', $this->trade())[0];
        Company::configure($this->copyAdmin, $this->riskInput() + ['master_id' => $this->masterId, 'cross_broker' => false, 'slippage_bps' => '4']);
        $this->assertSame('blocked', Engine::process($op));
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_same_broker_buy_sell_sl_tp_modify_partial_and_full_close(): void
    {
        $this->sandbox();
        $this->assertSame('completed', $this->execute('v2-buy', $this->trade()));
        $this->assertDatabaseHas('copy_positions', ['direction' => 'buy', 'stop_loss' => '1.00000000', 'take_profit' => '1.20000000']);
        $this->assertSame('completed', $this->execute('v2-mod', $this->trade('modify', ['stop_loss' => '1.05', 'take_profit' => '1.25'])));
        $this->assertSame('completed', $this->execute('v2-part', $this->trade('partial', ['close_fraction' => '0.5'])));
        $this->assertDatabaseHas('copy_positions', ['lot' => '0.05000000', 'stop_loss' => '1.05']);
        $this->assertSame('completed', $this->execute('v2-close', $this->trade('close')));
        $this->assertSame('completed', $this->execute('v2-sell', $this->trade('open', ['direction' => 'sell', 'stop_loss' => '1.2', 'take_profit' => '1'], 'sell-v2')));
        $this->assertDatabaseHas('copy_positions', ['direction' => 'sell', 'status' => 'open']);
    }

    public function test_off_stop_preserve_partial_and_tightening_but_reject_loosening_and_new_entries(): void
    {
        $this->sandbox();
        $this->execute('v2-buy', $this->trade());
        $entry = Engine::signal($this->copyAdmin, $this->masterId, 'v2-later', $this->trade('open', [], 'later'))[0];
        Settings::settings($this->copyAdmin, false, true, false);
        Copy::control($this->copyMember, $this->subId, 'stopped');
        $this->assertSame('blocked', Engine::process($entry));
        $this->assertSame('completed', $this->execute('v2-tight', $this->trade('modify', ['stop_loss' => '1.05'])));
        $this->assertSame('blocked', $this->execute('v2-loose', $this->trade('modify', ['stop_loss' => '1.01'])));
        $this->assertSame('completed', $this->execute('v2-part', $this->trade('partial', ['close_fraction' => '.5'])));
        $this->assertSame('completed', $this->execute('v2-close', $this->trade('close')));
    }

    public function test_partial_close_is_idempotent_and_cannot_increase_undersized_volume(): void
    {
        $this->sandbox();
        $this->execute('v2-buy', $this->trade());
        $part = Engine::signal($this->copyAdmin, $this->masterId, 'v2-part', $this->trade('partial', ['close_fraction' => '0.5']))[0];
        $this->assertSame('completed', Engine::process($part));
        $this->assertSame('completed', Engine::process($part));
        $this->assertDatabaseHas('copy_positions', ['lot' => '0.05']);
        $this->assertSame('blocked', $this->execute('v2-dust', $this->trade('partial', ['close_fraction' => '0.01'])));
        $this->assertDatabaseHas('copy_positions', ['lot' => '0.05']);
    }

    public function test_contract_sizes_and_steps_floor_volume_and_never_round_up(): void
    {
        $this->sandbox(false, 'cent');
        $spec = ['contract_size' => '250000', 'min_lot' => '.03', 'max_lot' => '1', 'step' => '.03', 'price_scale' => '1', 'currency' => 'USD'];
        Company::specifications($this->copyAdmin, $this->brokerId, ['EURUSD' => $spec + [], 'EURUSD.demo' => $spec]);
        $this->restart();
        $this->assertSame('completed', $this->execute('v2-sized', $this->trade()));
        $this->assertDatabaseHas('copy_positions', ['lot' => '0.09']);
        $this->assertSame('blocked', $this->execute('v2-small', $this->trade('open', ['master_lot' => '0.01'], 'small')));
        $this->assertDatabaseCount('copy_positions', 1);
    }

    public function test_slippage_and_missing_specifications_block_without_orders(): void
    {
        $this->sandbox();
        $snap = $this->snapshot();
        $snap['quotes']['EURUSD']['ask'] = '1.2';
        Copy::sandboxHeartbeat($this->copyAdmin, $this->accountId, $snap);
        $this->assertSame('blocked', $this->execute('v2-slip', $this->trade()));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_cross_broker_switch_and_contract_conversion_are_enforced(): void
    {
        $this->sandbox();
        $other = Settings::broker($this->copyAdmin, null, array_replace($this->brokerInput(), ['code' => 'synthetic-broker', 'name' => 'Synthetic Other Broker']));
        $spec = ['contract_size' => '200000', 'min_lot' => '.01', 'max_lot' => '1', 'step' => '.01', 'price_scale' => '1', 'currency' => 'USD'];
        Company::specifications($this->copyAdmin, $other, ['EURUSD.demo' => $spec]);
        $account = Copy::account($this->copyMember, $other, ['account_reference' => 'V2-CROSS-BROKER', 'account_type' => 'standard']);
        $e = Copy::evidence($this->copyAdmin, $account, $this->evidenceInput());
        Copy::review($this->copyReviewer, $e, true);
        $this->failClosed(fn () => Company::prepare($this->copyMember, $account));
        Company::configure($this->copyAdmin, $this->riskInput() + ['master_id' => $this->masterId, 'cross_broker' => true, 'slippage_bps' => '5']);
        $sub = Company::prepare($this->copyMember, $account);
        Copy::sandboxHeartbeat($this->copyAdmin, $account, $this->snapshot());
        Copy::connect($this->copyMember, $sub);
        $d = $this->consentInput();
        $d['account_id'] = $account;
        $d['request_key'] = 'v2-cross-broker-consent';
        $d['policy_hash'] = DB::table('copy_subscriptions')->where('id', $sub)->value('policy_hash');
        Copy::activate($this->copyMember, $sub, $d);
        $this->assertSame('completed', $this->execute('v2-cross', $this->trade()));
        $this->assertDatabaseHas('copy_positions', ['subscription_id' => $sub, 'lot' => '0.05']);
    }

    public function test_pending_order_trigger_and_expiry_never_replay_after_stop(): void
    {
        $this->sandbox();
        $pending = $this->trade('pending', ['pending_type' => 'buy_limit', 'pending_price' => '1.09', 'expires_at' => now()->addMinute()->toDateTimeString()]);
        $this->assertSame('completed', $this->execute('v2-pending', $pending));
        $this->assertDatabaseHas('copy_positions', ['status' => 'pending']);
        $snap = $this->snapshot();
        $snap['quotes']['EURUSD'] = ['master_price' => '1.09', 'bid' => '1.09', 'ask' => '1.09'];
        Copy::sandboxHeartbeat($this->copyAdmin, $this->accountId, $snap);
        $this->assertSame('completed', $this->execute('v2-trigger', $this->trade('trigger')));
        $this->assertDatabaseHas('copy_positions', ['status' => 'open']);
        $pending['position_key'] = 'pending-stop';
        $pending['pending_price'] = '1.08';
        $this->execute('v2-pending2', $pending);
        Copy::control($this->copyMember, $this->subId, 'stopped');
        $this->assertDatabaseHas('copy_positions', ['master_position_key' => 'pending-stop', 'status' => 'cancelled']);
        $this->restart();
        $this->assertSame('blocked', $this->execute('v2-trigger2', $this->trade('trigger', [], 'pending-stop')));
    }

    public function test_publisher_dedupes_events_and_rejects_gaps_expiry_and_member_publish(): void
    {
        $this->sandbox();
        $event = ['event_key' => 'publisher-v2-1', 'sequence' => 1, 'observed_at' => now()->toIso8601String(), 'simulated' => true, 'trade' => $this->trade()];
        $ids = Publisher::publish($this->copyAdmin, $this->masterId, $event);
        $this->assertSame($ids, Publisher::publish($this->copyAdmin, $this->masterId, $event));
        $this->assertSame('completed', Engine::process($ids[0]));
        $this->failClosed(fn () => Publisher::publish($this->copyMember, $this->masterId, $event));
        $event['event_key'] = 'publisher-v2-gap';
        $event['sequence'] = 3;
        $this->failClosed(fn () => Publisher::publish($this->copyAdmin, $this->masterId, $event));
        $event['sequence'] = 2;
        $event['observed_at'] = now()->subMinutes(3)->toIso8601String();
        $this->failClosed(fn () => Publisher::publish($this->copyAdmin, $this->masterId, $event));
        $this->assertDatabaseCount('copy_positions', 1);
    }

    public function test_mandatory_ib_rechecked_for_company_orders(): void
    {
        $this->sandbox();
        $id = Engine::signal($this->copyAdmin, $this->masterId, 'v2-ib', $this->trade())[0];
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['ib_verified' => false]);
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_snapshot_detector_identifies_company_bot_events_without_touching_the_bot(): void
    {
        $empty = ['simulated' => true, 'captured_at' => now()->toIso8601String(), 'positions' => []];
        $one = $empty;
        $one['positions']['bot-100'] = ['symbol' => 'EURUSD', 'direction' => 'buy', 'master_lot' => '1', 'status' => 'open', 'stop_loss' => '1', 'take_profit' => '1.2'];
        $this->assertSame('open', Publisher::detect($empty, $one)[0]['action']);
        $changed = $one;
        $changed['positions']['bot-100']['master_lot'] = '.5';
        $changed['positions']['bot-100']['stop_loss'] = '1.05';
        $events = Publisher::detect($one, $changed);
        $this->assertSame(['partial', 'modify'], array_column($events, 'action'));
        $this->assertSame('0.50000000', $events[0]['close_fraction']);
        $this->assertSame('close', Publisher::detect($changed, $empty)[0]['action']);
        $changed['simulated'] = false;
        $this->failClosed(fn () => Publisher::detect($one, $changed));
    }

    public function test_expired_and_cancelled_pending_orders_never_trigger(): void
    {
        $this->sandbox();
        $pending = $this->trade('pending', ['pending_type' => 'buy_limit', 'pending_price' => '1.09', 'expires_at' => now()->addMinute()->toDateTimeString()]);
        $this->execute('expiry-pending', $pending);
        DB::table('copy_positions')->where('master_position_key', 'position-v2')->update(['expires_at' => now()->subSecond()]);
        $this->assertSame('blocked', $this->execute('expiry-trigger', $this->trade('trigger')));
        $this->assertDatabaseMissing('copy_positions', ['status' => 'open']);
        $this->assertDatabaseCount('copy_sandbox_orders', 1);
    }

    public function test_pending_close_before_worker_cancels_entry_without_a_fill(): void
    {
        $this->sandbox();
        $pending = $this->trade('pending', ['pending_type' => 'sell_stop', 'direction' => 'sell', 'pending_price' => '1.09', 'stop_loss' => '1.2', 'take_profit' => '1', 'expires_at' => now()->addMinute()->toDateTimeString()]);
        $id = Engine::signal($this->copyAdmin, $this->masterId, 'pending-late', $pending)[0];
        $this->assertSame('completed', $this->execute('cancel-first', $this->trade('close')));
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_source_broker_off_on_cannot_replay_previously_queued_entries(): void
    {
        $this->sandbox();
        $id = Engine::signal($this->copyAdmin, $this->masterId, 'source-off-queued', $this->trade())[0];
        Settings::broker($this->copyAdmin, $this->brokerId, array_replace($this->brokerInput(), ['enabled' => false]));
        Settings::broker($this->copyAdmin, $this->brokerId, $this->brokerInput());
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_missing_contract_spec_and_unsupported_currency_are_fail_closed(): void
    {
        $this->sandbox();
        DB::table('copy_brokers')->where('id', $this->brokerId)->update(['instrument_specs' => '{}']);
        $this->assertSame('blocked', $this->execute('missing-spec', $this->trade()));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
        $this->failClosed(fn () => Company::specifications($this->copyAdmin, $this->brokerId, ['EURUSD' => ['contract_size' => '100000', 'min_lot' => '.01', 'max_lot' => '100', 'step' => '.01', 'price_scale' => '1', 'currency' => 'EUR']]));
    }

    public function test_expired_ib_allows_only_tightening_protection_and_supported_exits(): void
    {
        $this->sandbox();
        $this->execute('ib-open', $this->trade());
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['expires_at' => now()->subSecond()]);
        $this->assertSame('blocked', $this->execute('ib-loosen', $this->trade('modify', ['stop_loss' => '.99'])));
        $this->assertSame('completed', $this->execute('ib-tighten', $this->trade('modify', ['stop_loss' => '1.05'])));
        $this->assertSame('completed', $this->execute('ib-exit', $this->trade('close')));
    }

    public function test_out_of_order_modification_cannot_overwrite_newer_protection(): void
    {
        $this->sandbox();
        $this->execute('ordered-open', $this->trade());
        $early = Engine::signal($this->copyAdmin, $this->masterId, 'mod-early', $this->trade('modify', ['stop_loss' => '1.02']))[0];
        $later = Engine::signal($this->copyAdmin, $this->masterId, 'mod-later', $this->trade('modify', ['stop_loss' => '1.05']))[0];
        $this->assertSame('completed', Engine::process($later));
        $this->assertSame('blocked', Engine::process($early));
        $this->assertDatabaseHas('copy_positions', ['stop_loss' => '1.05']);
    }

    public function test_one_click_connection_uses_company_policy_and_requires_explicit_consent(): void
    {
        $this->sandbox(false);
        Copy::control($this->copyMember, $this->subId, 'stopped');
        $this->actingAs($this->copyMember)->post(route('member.copy-trading.prepare', $this->accountId))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'connected']);
        $this->assertDatabaseCount('copy_consents', 0);
        $this->post(route('member.copy-trading.activate', $this->subId), $this->consentInput())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'active']);
        $capture = getenv('COPY_TRADING_V2_CAPTURE_DIR');
        if ($capture) {
            if (! is_dir($capture)) {
                mkdir($capture, 0700, true);
            }
            file_put_contents($capture.'/member.html', $this->get(route('member.copy-trading'))->getContent());
            file_put_contents($capture.'/admin.html', $this->actingAs($this->copyAdmin)->get(route('admin.copy-trading'))->getContent());
        }
    }
}
