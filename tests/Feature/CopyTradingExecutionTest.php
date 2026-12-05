<?php

namespace Tests\Feature;

use App\Jobs\ProcessCopyTradingOperation;
use App\Services\CopyTradingConfigService as Settings;
use App\Services\CopyTradingExecutionService as Engine;
use App\Services\CopyTradingService as Copy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CopyTradingFixtures;
use Tests\TestCase;

final class CopyTradingExecutionTest extends TestCase
{
    use CopyTradingFixtures,RefreshDatabase;

    private function open(string $key = 'signal-open-001', string $position = 'position-001', string $lot = '1'): int
    {
        return Engine::signal($this->copyAdmin, $this->masterId, $key, ['action' => 'open', 'position_key' => $position, 'symbol' => 'EURUSD', 'direction' => 'buy', 'master_lot' => $lot])[0];
    }

    private function close(string $key = 'signal-close-001', string $position = 'position-001'): int
    {
        return Engine::signal($this->copyAdmin, $this->masterId, $key, ['action' => 'close', 'position_key' => $position])[0];
    }

    public function test_equity_proportional_sizing_symbol_mapping_and_idempotent_execution(): void
    {
        $this->sandbox();
        $id = $this->open();
        $this->assertSame('completed', Engine::process($id));
        $this->assertSame($id, $this->open());
        $this->assertSame('completed', Engine::process($id));
        $this->assertDatabaseCount('copy_positions', 1);
        $this->assertDatabaseCount('copy_sandbox_orders', 1);
        $this->assertDatabaseHas('copy_positions', ['symbol' => 'EURUSD.demo', 'direction' => 'buy', 'lot' => '0.10000000']);
        Queue::assertPushedOn('copy-trading', ProcessCopyTradingOperation::class);
    }

    public function test_cent_normalization_matches_standard_risk_and_max_lot(): void
    {
        $this->sandbox(true, 'cent');
        $id = $this->open();
        $this->assertSame('completed', Engine::process($id));
        $this->assertDatabaseHas('copy_positions', ['lot' => '0.10000000']);
        $this->assertSame('1000.00000000', Engine::base('100000', 'cent'));
    }

    public function test_fixed_lot_and_cap_and_minimum_volume_are_enforced(): void
    {
        $this->sandbox(false);
        Copy::control($this->copyMember, $this->subId, 'paused');
        $r = $this->riskInput();
        $r['mode'] = 'fixed';
        $r['fixed_lot'] = '0.03';
        $this->companyPolicy($this->masterId, $r);
        Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $r);
        Copy::connect($this->copyMember, $this->subId);
        Copy::activate($this->copyMember, $this->subId, $this->consentInput());
        $id = $this->open();
        $this->assertSame('completed', Engine::process($id));
        $this->assertDatabaseHas('copy_positions', ['lot' => '0.03000000']);
    }

    public function test_global_off_blocks_queued_entries_but_preserves_risk_reducing_exits(): void
    {
        $this->sandbox();
        $id = $this->open();
        $this->assertSame('completed', Engine::process($id));
        $later = $this->open('signal-open-002', 'position-002');
        Settings::settings($this->copyAdmin, false, true, false);
        $this->assertSame('blocked', Engine::process($later));
        $this->assertDatabaseCount('copy_positions', 1);
        $this->assertSame('completed', Engine::process($this->close()));
        $this->assertDatabaseHas('copy_positions', ['status' => 'closed']);
        $this->assertDatabaseCount('copy_consents', 1);
    }

    public function test_member_stop_and_emergency_pause_block_entries_but_not_exits(): void
    {
        $this->sandbox();
        Engine::process($this->open());
        $later = $this->open('signal-open-002', 'position-002');
        Settings::settings($this->copyAdmin, true, true, true);
        Copy::control($this->copyMember, $this->subId, 'stopped');
        $this->assertSame('blocked', Engine::process($later));
        $this->assertSame('completed', Engine::process($this->close()));
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'stopped']);
    }

    public function test_broker_off_stale_heartbeat_and_expired_ib_are_rechecked_at_execution(): void
    {
        $this->sandbox();
        $id = $this->open();
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['expires_at' => now()->subSecond()]);
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_stale_snapshot_pauses_without_submitting(): void
    {
        $this->sandbox();
        $id = $this->open();
        DB::table('copy_accounts')->where('id', $this->accountId)->update(['heartbeat_at' => now()->subMinutes(2)]);
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'paused']);
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_drawdown_and_daily_loss_limits_pause_without_orders(): void
    {
        $this->sandbox();
        $d = $this->snapshot();
        $d['equity'] = '890';
        Copy::sandboxHeartbeat($this->copyAdmin, $this->accountId, $d);
        $this->assertSame('blocked', Engine::process($this->open()));
        $this->assertDatabaseCount('copy_positions', 0);
    }

    public function test_daily_loss_limit_independent_of_drawdown(): void
    {
        $this->sandbox();
        $d = $this->snapshot();
        $d['daily_pnl'] = '-31';
        Copy::sandboxHeartbeat($this->copyAdmin, $this->accountId, $d);
        $this->assertSame('blocked', Engine::process($this->open()));
        $this->assertDatabaseCount('copy_positions', 0);
    }

    public function test_unknown_symbol_and_conflicting_duplicate_cannot_open(): void
    {
        $this->sandbox();
        $id = $this->open();
        $this->failClosed(fn () => $this->open('signal-open-001', 'position-001', '2'));
        DB::table('copy_brokers')->where('id', $this->brokerId)->update(['symbol_map' => '{}']);
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_positions', 0);
    }

    public function test_same_master_position_with_different_signal_key_is_not_duplicated(): void
    {
        $this->sandbox();
        Engine::process($this->open());
        $id = $this->open('signal-open-002');
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 1);
    }

    public function test_uncertain_delivery_is_reconciled_before_retry_even_after_global_off(): void
    {
        $this->sandbox();
        $id = $this->open();
        $result = ['simulated' => true, 'broker_reference' => 'SANDBOX-'.$id, 'action' => 'open', 'order' => ['symbol' => 'EURUSD.demo', 'direction' => 'buy', 'lot' => '0.1']];
        DB::table('copy_sandbox_orders')->insert(['operation_id' => $id, 'broker_reference' => 'SANDBOX-'.$id, 'result' => json_encode($result), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('copy_operations')->where('id', $id)->update(['status' => 'uncertain']);
        Settings::settings($this->copyAdmin, false, true, false);
        $this->assertSame('completed', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 1);
        $this->assertDatabaseCount('copy_positions', 1);
    }

    public function test_adapter_failure_is_redacted_recoverable_and_never_success(): void
    {
        $this->sandbox();
        $id = $this->open();
        DB::table('copy_brokers')->where('id', $this->brokerId)->update(['adapter_key' => 'unavailable_native']);
        $this->assertSame('uncertain', Engine::process($id));
        $this->assertDatabaseHas('copy_operations', ['id' => $id, 'last_error' => 'adapter_unavailable']);
        DB::table('copy_operations')->where('id', $id)->update(['updated_at' => now()->subMinutes(3)]);
        $this->artisan('copy-trading:recover', ['--limit' => '10'])->assertSuccessful();
        Queue::assertPushed(ProcessCopyTradingOperation::class);
        for ($i = 0; $i < 4; $i++) {
            Engine::process($id);
        }$this->assertDatabaseHas('copy_operations', ['id' => $id, 'status' => 'failed']);
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'paused']);
    }

    public function test_policy_changes_require_new_explicit_consent(): void
    {
        $this->sandbox();
        $id = $this->open();
        $d = $this->brokerInput();
        $d['fee_disclosure'] = 'Changed sandbox fee policy requires a new explicit disclosure acceptance.';
        Settings::broker($this->copyAdmin, $this->brokerId, $d);
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_positions', 0);
    }

    public function test_module_never_changes_existing_financial_balances_ledger_or_matrix(): void
    {
        $this->sandbox();
        $before = $this->financialSnapshot();
        Engine::process($this->open());
        Engine::process($this->close());
        Copy::control($this->copyMember, $this->subId, 'stopped');
        $this->assertSame($before, $this->financialSnapshot());
        $this->assertDatabaseCount('copy_broker_commissions', 0);
    }

    public function test_verified_cent_contract_lot_units_are_converted_before_cap(): void
    {
        $this->sandbox(false, 'cent');
        Copy::control($this->copyMember, $this->subId, 'paused');
        $d = $this->evidenceInput('cent');
        $d['lot_units'] = '0.01';
        $e = Copy::evidence($this->copyAdmin, $this->accountId, $d);
        Copy::review($this->copyReviewer, $e, true);
        $risk = $this->riskInput();
        $risk['max_lot'] = '100';
        $this->companyPolicy($this->masterId, $risk);
        Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $risk);
        Copy::connect($this->copyMember, $this->subId);
        Copy::activate($this->copyMember, $this->subId, $this->consentInput());
        $this->assertSame('completed', Engine::process($this->open()));
        $this->assertDatabaseHas('copy_positions', ['lot' => '10.00000000']);
    }

    public function test_minimum_sandbox_step_is_not_rounded_up_into_a_larger_trade(): void
    {
        $this->sandbox();
        $id = $this->open('small-signal', 'small-position', '0.01');
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_positions', 0);
    }

    public function test_late_queue_failure_cannot_overwrite_a_completed_operation(): void
    {
        $this->sandbox();
        $id = $this->open();
        Engine::process($id);
        (new ProcessCopyTradingOperation($id))->failed(new \RuntimeException('SECRET_MUST_NOT_LOG'));
        $this->assertDatabaseHas('copy_operations', ['id' => $id, 'status' => 'completed']);
        $this->assertStringNotContainsString('SECRET_MUST_NOT_LOG', DB::table('copy_audits')->get()->toJson());
    }

    public function test_failed_operation_manual_reconciliation_never_resubmits(): void
    {
        $this->sandbox();
        $id = $this->open();
        (new ProcessCopyTradingOperation($id))->failed(new \RuntimeException('SECRET_MUST_NOT_LOG'));
        $this->assertFalse(Engine::reconcileOnly($this->copyAdmin, $id));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'paused']);
    }

    public function test_broker_off_is_rechecked_by_waiting_execution_and_maximum_lot_caps_sizing(): void
    {
        $this->sandbox();
        $this->assertSame('completed', Engine::process($this->open('cap-signal', 'cap-position', '50')));
        $this->assertDatabaseHas('copy_positions', ['lot' => '0.10000000']);
        $id = $this->open('after-disable', 'new-position');
        DB::table('copy_brokers')->where('id', $this->brokerId)->update(['enabled' => false]);
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_positions', 1);
    }

    public function test_unmapped_instrument_is_not_implicitly_copied(): void
    {
        $this->sandbox();
        $id = Engine::signal($this->copyAdmin, $this->masterId, 'unknown-symbol', ['action' => 'open', 'position_key' => 'unknown-position', 'symbol' => 'XAUUSD', 'direction' => 'sell', 'master_lot' => '1'])[0];
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    private function financialSnapshot(): string
    {
        $data = [];
        foreach (['financial_ledger', 'financial_settings', 'company_wallet', 'staking_positions', 'staking_profit_statements', 'staking_profit_allocations', 'activation_packages', 'commission_restakes', 'member_deposit_requests', 'withdrawal_requests', 'withdrawal_events', 'withdrawal_payment_submissions', 'withdrawal_payment_evidence', 'withdrawal_settings', 'level_settings', 'generation_member_allocations', 'generation_income_settlements', 'profit_sharing_fundings', 'profit_sharing_settings', 'profit_sharing_reserve_accounts', 'profit_sharing_self_reserves', 'self_income_settlements', 'magic_matrix_positions', 'magic_matrix_cycles', 'magic_matrix_settings', 'magic_matrix_level_rates', 'magic_income_entitlements', 'magic_equal_entitlements', 'magic_equal_settlement_runs'] as $table) {
            $data[$table] = DB::table($table)->get()->map(fn ($row) => json_encode((array) $row, JSON_THROW_ON_ERROR))->sort()->values()->all();
        }
        $data['users'] = DB::table('users')->orderBy('id')->get(['id', 'available_balance', 'activation_balance', 'total_investment', 'status', 'sponsor_user_id'])->toJson();

        return hash('sha256', json_encode($data));
    }

    public function test_sandbox_signal_route_requires_admin_and_member_cannot_inject_heartbeat(): void
    {
        $this->sandbox();
        $this->actingAs($this->copyMember)->post(route('admin.copy-trading.heartbeat', $this->accountId), $this->snapshot())->assertForbidden();
        $this->actingAs($this->copyMember)->post(route('admin.copy-trading.signal', $this->masterId), ['external_key' => 'evil'])->assertForbidden();
    }
}
