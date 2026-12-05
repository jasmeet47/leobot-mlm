<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CompanyCopyTradingService;
use App\Services\CopyTradingConfigService as Settings;
use App\Services\CopyTradingExecutionService as Engine;
use App\Services\CopyTradingService as Copy;
use App\Services\SandboxCopyTradingAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CopyTradingFixtures;
use Tests\TestCase;

final class CopyTradingV11Test extends TestCase
{
    use CopyTradingFixtures,RefreshDatabase;

    private function entry(string $key = 'v11-entry', string $position = 'v11-position'): int
    {
        return Engine::signal($this->copyAdmin, $this->masterId, $key, ['action' => 'open', 'position_key' => $position, 'symbol' => 'EURUSD', 'direction' => 'buy', 'master_lot' => '1'])[0];
    }

    private function restart(string $key): void
    {
        Copy::connect($this->copyMember, $this->subId);
        $d = $this->consentInput();
        $d['request_key'] = $key;
        Copy::activate($this->copyMember, $this->subId, $d);
    }

    public function test_member_stop_permanently_cancels_old_entries_even_after_explicit_restart(): void
    {
        $this->sandbox();
        $id = $this->entry();
        Copy::control($this->copyMember, $this->subId, 'stopped');
        $this->restart('v11_restart_consent_01');
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_global_off_then_on_cannot_replay_an_old_queued_entry(): void
    {
        $this->sandbox();
        $id = $this->entry();
        Settings::settings($this->copyAdmin, false, true, false);
        Settings::settings($this->copyAdmin, true, true, false);
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_positions', 0);
    }

    public function test_activation_intent_cannot_target_another_account_even_with_a_valid_policy_hash(): void
    {
        $this->sandbox(false);
        $d = $this->consentInput();
        $d['account_id'] = $this->accountId + 100;
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $d));
        $this->assertDatabaseCount('copy_consents', 0);
    }

    public function test_master_close_before_open_worker_cancels_the_pending_entry(): void
    {
        $this->sandbox();
        $open = $this->entry();
        $close = Engine::signal($this->copyAdmin, $this->masterId, 'v11-close', ['action' => 'close', 'position_key' => 'v11-position'])[0];
        $this->assertSame('completed', Engine::process($close));
        $this->assertSame('blocked', Engine::process($open));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_company_strategy_is_not_editable_in_member_forms(): void
    {
        $this->sandbox(false);
        Copy::control($this->copyMember, $this->subId, 'paused');
        $master = Settings::master($this->copyAdmin, $this->brokerId, ['name' => 'Second Synthetic Master', 'account_reference' => 'SECOND-SANDBOX-MASTER', 'strategy_id' => 'SANDBOX-TWO', 'account_type' => 'standard', 'lot_units' => '1', 'enabled' => true]);
        $r = $this->riskInput();
        $r['mode'] = 'fixed';
        $this->companyPolicy($master, $r);
        Copy::prepare($this->copyMember, $this->accountId, $master, $r);
        $response = $this->actingAs($this->copyMember)->get(route('member.copy-trading'))->assertOk();
        $doc = new \DOMDocument;
        @$doc->loadHTML($response->getContent());
        $xpath = new \DOMXPath($doc);
        $this->assertSame(0, $xpath->query('//select[@name="master_id"]')->length);
        $this->assertSame(0, $xpath->query('//select[@name="mode"]')->length);
    }

    private function anotherSubscription(User $owner, string $reference, int $master, array $risk, string $country = 'GB'): array
    {
        $account = Copy::account($owner, $this->brokerId, ['account_reference' => $reference, 'account_type' => 'standard']);
        $e = $this->evidenceInput();
        $e['owner_user_id'] = $owner->id;
        $e['country'] = $country;
        $evidence = Copy::evidence($this->copyAdmin, $account, $e);
        Copy::review($this->copyReviewer, $evidence, true);
        $this->companyPolicy($master, $risk);
        $sub = Copy::prepare($owner, $account, $master, $risk);
        Copy::sandboxHeartbeat($this->copyAdmin, $account, $this->snapshot());

        return [$account, $sub];
    }

    public function test_divergent_account_and_subscription_ids_map_forms_and_dashboard_to_the_owner(): void
    {
        $this->sandbox(false);
        Copy::account($this->copyMember, $this->brokerId, ['account_reference' => 'V11-PENDING-GAP', 'account_type' => 'standard']);
        $master = Settings::master($this->copyAdmin, $this->brokerId, ['name' => 'V11 Second Master', 'account_reference' => 'V11-MASTER-SECOND', 'strategy_id' => 'V11-SECOND', 'account_type' => 'standard', 'lot_units' => '1', 'enabled' => true]);
        $risk = $this->riskInput();
        $risk['mode'] = 'fixed';
        $risk['fixed_lot'] = '0.03';
        [$account,$sub] = $this->anotherSubscription($this->copyMember, 'V11-SECOND-ACCOUNT', $master, $risk, 'ZA');
        $this->assertNotSame($account, $sub);
        $other = User::factory()->create(['role' => 'member', 'status' => 'active']);
        [$foreignAccount,$foreignSub] = $this->anotherSubscription($other, 'V11-FOREIGN-ACCOUNT', $master, $risk);
        $response = $this->actingAs($this->copyMember)->get(route('member.copy-trading'))->assertOk();
        $doc = new \DOMDocument;
        @$doc->loadHTML($response->getContent());
        $xp = new \DOMXPath($doc);
        $root = '//*[@id="copy-account-'.$account.'"]';
        $this->assertSame((string) $sub, $xp->evaluate('string('.$root.'/@data-copy-subscription-id)'));
        $this->assertSame(route('member.copy-trading.activate', $sub), $xp->evaluate('string('.$root.'//form[.//input[@name="policy_hash"]]/@action)'));
        $this->assertSame((string) $account, $xp->evaluate('string('.$root.'//input[@name="account_id"]/@value)'));
        $this->assertSame('ZA', $xp->evaluate('string('.$root.'//input[@name="country"]/@value)'));
        $this->assertSame(0, $xp->query($root.'//select[@name="master_id"]')->length);
        $this->assertSame(0, $xp->query($root.'//select[@name="mode"]')->length);
        $this->assertSame(0, $xp->query('//*[@id="copy-account-'.$foreignAccount.'"]')->length);
        $dash = $this->get(route('member.dashboard'))->assertOk();
        $dash->assertSee('#copy-account-'.$account, false)->assertDontSee('#copy-account-'.$foreignAccount, false);
        $capture = getenv('COPY_TRADING_V11_CAPTURE_DIR');
        if ($capture) {
            if (! is_dir($capture)) {
                mkdir($capture, 0700, true);
            }
            file_put_contents($capture.'/member.html', $response->getContent());
            file_put_contents($capture.'/dashboard.html', $dash->getContent());
            $admin = $this->actingAs($this->copyAdmin)->get(route('admin.copy-trading'))->assertOk();
            file_put_contents($capture.'/admin.html', $admin->getContent());
            $this->actingAs($this->copyMember);
        }
        CompanyCopyTradingService::prepare($this->copyMember, $account);
        Copy::connect($this->copyMember, $sub);
        $d = $this->consentInput();
        $d['account_id'] = $account;
        $d['country'] = 'ZA';
        $d['policy_hash'] = DB::table('copy_subscriptions')->where('id', $sub)->value('policy_hash');
        $d['request_key'] = 'v11_account_specific_consent';
        $this->post(route('member.copy-trading.activate', $sub), $d)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $sub, 'status' => 'active']);
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'paused']);
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $foreignSub, 'status' => 'verified']);
    }

    public function test_queued_entry_expires_even_if_a_new_heartbeat_is_fresh(): void
    {
        $this->sandbox();
        $id = $this->entry();
        DB::table('copy_operations')->where('id', $id)->update(['created_at' => now()->subSeconds(61)]);
        Copy::sandboxHeartbeat($this->copyAdmin, $this->accountId, $this->snapshot());
        $this->assertSame('blocked', Engine::process($id));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_future_or_unlabelled_snapshot_cannot_authorize_activation(): void
    {
        $this->sandbox(false);
        $a = DB::table('copy_accounts')->where('id', $this->accountId)->first();
        $snap = json_decode($a->snapshot, true);
        $snap['captured_at'] = now()->addHour()->toIso8601String();
        DB::table('copy_accounts')->where('id', $this->accountId)->update(['snapshot' => json_encode($snap)]);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
        Copy::sandboxHeartbeat($this->copyAdmin, $this->accountId, $this->snapshot());
        $snap = json_decode(DB::table('copy_accounts')->where('id', $this->accountId)->value('snapshot'), true);
        unset($snap['simulated']);
        DB::table('copy_accounts')->where('id', $this->accountId)->update(['snapshot' => json_encode($snap)]);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
    }

    public function test_direct_sandbox_adapter_cannot_claim_a_production_fill(): void
    {
        $this->sandbox(false);
        $this->app->instance('env', 'production');
        $adapter = new SandboxCopyTradingAdapter;
        $this->assertFalse($adapter->ready());
        $this->failClosed(fn () => $adapter->execute((object) ['id' => 123, 'action' => 'open'], []));
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_pending_entry_must_be_reconciled_before_strategy_changes(): void
    {
        $this->sandbox();
        $id = $this->entry();
        Copy::control($this->copyMember, $this->subId, 'stopped');
        $this->failClosed(fn () => Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $this->riskInput()));
        $this->assertFalse(Engine::reconcileOnly($this->copyAdmin, $id));
        $this->assertDatabaseHas('copy_operations', ['id' => $id, 'status' => 'blocked']);
        Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $this->riskInput());
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_same_source_keys_from_a_new_master_are_not_confused_with_old_history(): void
    {
        $this->sandbox();
        $open = $this->entry('reused-signal', 'reused-position');
        Engine::process($open);
        $close = Engine::signal($this->copyAdmin, $this->masterId, 'reused-close', ['action' => 'close', 'position_key' => 'reused-position'])[0];
        Engine::process($close);
        Copy::control($this->copyMember, $this->subId, 'stopped');
        $next = Settings::master($this->copyAdmin, $this->brokerId, ['name' => 'New Master', 'account_reference' => 'V11-NEW-MASTER', 'strategy_id' => 'V11-NEW-STRATEGY', 'account_type' => 'standard', 'lot_units' => '1', 'enabled' => true]);
        $this->companyPolicy($next, $this->riskInput());
        Copy::prepare($this->copyMember, $this->accountId, $next, $this->riskInput());
        $this->restart('v11_new_master_consent');
        $id = Engine::signal($this->copyAdmin, $next, 'reused-signal', ['action' => 'open', 'position_key' => 'reused-position', 'symbol' => 'EURUSD', 'direction' => 'buy', 'master_lot' => '1'])[0];
        $this->assertSame('completed', Engine::process($id));
        $this->assertDatabaseCount('copy_positions', 2);
        $this->assertDatabaseHas('copy_positions', ['master_id' => $this->masterId, 'status' => 'closed']);
        $this->assertDatabaseHas('copy_positions', ['master_id' => $next, 'status' => 'open']);
    }

    public function test_close_reconciles_a_lost_open_acknowledgement_without_creating_a_fresh_entry(): void
    {
        $this->sandbox();
        $id = $this->entry();
        $result = ['simulated' => true, 'broker_reference' => 'SANDBOX-'.$id, 'action' => 'open', 'order' => ['symbol' => 'EURUSD.demo', 'direction' => 'buy', 'lot' => '0.1']];
        DB::table('copy_sandbox_orders')->insert(['operation_id' => $id, 'broker_reference' => 'SANDBOX-'.$id, 'result' => json_encode($result), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('copy_operations')->where('id', $id)->update(['status' => 'uncertain']);
        Copy::control($this->copyMember, $this->subId, 'stopped');
        Settings::settings($this->copyAdmin, false, true, true);
        $close = Engine::signal($this->copyAdmin, $this->masterId, 'close-lost-ack', ['action' => 'close', 'position_key' => 'v11-position'])[0];
        $this->assertSame('completed', Engine::process($close));
        $this->assertDatabaseCount('copy_sandbox_orders', 2);
        $this->assertDatabaseHas('copy_positions', ['open_operation_id' => $id, 'status' => 'closed']);
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'stopped']);
    }

    public function test_off_can_be_saved_after_compliance_expiry_and_old_sources_fail_closed(): void
    {
        $this->sandbox(false);
        $d = $this->brokerInput();
        $d['enabled'] = false;
        $d['compliance_expires_at'] = now()->subDay()->toDateTimeString();
        Settings::broker($this->copyAdmin, $this->brokerId, $d);
        $this->assertDatabaseHas('copy_brokers', ['id' => $this->brokerId, 'enabled' => false]);
        $d = $this->brokerInput();
        $d['official_domains'] = ['example.test'];
        $d['referral_url'] = 'https://example.test/';
        Settings::broker($this->copyAdmin, $this->brokerId, $d);
        $this->failClosed(fn () => Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $this->riskInput()));
    }

    public function test_adapter_retries_cannot_replace_a_member_stop_with_pause(): void
    {
        $this->sandbox();
        $id = $this->entry();
        Copy::control($this->copyMember, $this->subId, 'stopped');
        DB::table('copy_brokers')->where('id', $this->brokerId)->update(['adapter_key' => 'unavailable_native']);
        for ($i = 0; $i < 5; $i++) {
            Engine::process($id);
        }
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'stopped']);
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
    }

    public function test_placeholder_fees_and_missing_account_intent_fail_closed(): void
    {
        $this->sandbox(false);
        $d = $this->consentInput();
        unset($d['account_id']);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $d));
        Copy::control($this->copyMember, $this->subId, 'paused');
        $b = $this->brokerInput();
        $b['fee_disclosure'] = 'Fees have not been configured. Activation is unavailable.';
        Settings::broker($this->copyAdmin, $this->brokerId, $b);
        Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $this->riskInput());
        $this->failClosed(fn () => Copy::connect($this->copyMember, $this->subId));
        $this->assertDatabaseCount('copy_consents', 0);
    }

    public function test_expired_verification_is_not_presented_as_current_in_consent_forms(): void
    {
        $this->sandbox(false);
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['expires_at' => now()->subSecond()]);
        $response = $this->actingAs($this->copyMember)->get(route('member.copy-trading'))->assertOk()->assertSee('Verification: expired');
        $doc = new \DOMDocument;
        @$doc->loadHTML($response->getContent());
        $xp = new \DOMXPath($doc);
        $this->assertSame(1, $xp->query('//*[@id="copy-account-'.$this->accountId.'"]//form[contains(@action,"/activate")]//button[@disabled]')->length);
    }
}
