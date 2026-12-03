<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CopyTradingAdapterRegistry;
use App\Services\CopyTradingConfigService as Settings;
use App\Services\CopyTradingService as Copy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\CopyTradingFixtures;
use Tests\TestCase;

final class CopyTradingTest extends TestCase
{
    use CopyTradingFixtures,RefreshDatabase;

    public function test_secure_defaults_and_member_broker_cards(): void
    {
        $s = DB::table('copy_trading_settings')->first();
        $this->assertFalse((bool) $s->enabled);
        $this->assertTrue((bool) $s->mandatory_ib);
        $this->assertSame(0, DB::table('copy_brokers')->where('enabled', true)->count());
        $u = User::factory()->create(['role' => 'member', 'status' => 'active']);
        config(['leobot_auth.member_pin_required' => false]);
        $r = $this->actingAs($u)->get(route('member.copy-trading'));
        $r->assertOk()->assertSee('Exness')->assertSee('RoboForex')->assertSee('IC Markets')->assertSee('Official native API adapter unavailable', false);
        $this->actingAs($u)->get(route('member.dashboard'))->assertOk()->assertSee('Multi-Broker Copy Trading')->assertSee('View Copy Trading');
    }

    public function test_ownership_and_ib_are_not_self_declared_and_two_reviewers_required(): void
    {
        $this->sandbox(false);
        DB::table('copy_accounts')->where('id', $this->accountId)->update(['status' => 'pending_verification']);
        $d = $this->evidenceInput();
        $e = Copy::evidence($this->copyAdmin, $this->accountId, $d);
        $this->failClosed(fn () => Copy::review($this->copyAdmin, $e, true));
        $this->failClosed(fn () => Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $this->riskInput()));
        Copy::review($this->copyReviewer, $e, true);
        $this->assertDatabaseHas('copy_accounts', ['id' => $this->accountId, 'status' => 'verified']);
    }

    public function test_global_mandatory_ib_overrides_broker_optional(): void
    {
        $this->sandbox(false);
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['ib_verified' => false]);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
        $this->assertDatabaseCount('copy_consents', 0);
    }

    public function test_global_optional_does_not_override_broker_required(): void
    {
        $this->sandbox(false);
        Settings::settings($this->copyAdmin, true, false, false);
        DB::table('copy_brokers')->where('id', $this->brokerId)->update(['ib_policy' => 'required']);
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['ib_verified' => false]);
        $this->failClosed(fn () => Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $this->riskInput()));
    }

    public function test_optional_ib_still_requires_ownership_and_current_consent(): void
    {
        $this->sandbox(false);
        Copy::control($this->copyMember, $this->subId, 'paused');
        Settings::settings($this->copyAdmin, true, false, false);
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['ib_verified' => false]);
        Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $this->riskInput());
        Copy::connect($this->copyMember, $this->subId);
        Copy::activate($this->copyMember, $this->subId, $this->consentInput());
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'active']);
    }

    public function test_expired_rejected_wrong_partner_and_unavailable_records_block_activation(): void
    {
        $this->sandbox(false);
        $original = DB::table('copy_verifications')->where('account_id', $this->accountId)->first();
        foreach ([['expires_at' => now()->subSecond()], ['status' => 'rejected'], ['partner_id' => 'OTHER-IB'], ['ownership_verified' => false]] as $change) {
            DB::table('copy_verifications')->where('id', $original->id)->update($change);
            $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
            DB::table('copy_verifications')->where('id', $original->id)->update((array) $original);
        }
    }

    public function test_each_explicit_disclosure_is_required_and_jurisdiction_matches_verified_record(): void
    {
        $this->sandbox(false);
        foreach (['consent', 'risk_accepted', 'fees_accepted', 'jurisdiction_eligible'] as $field) {
            $d = $this->consentInput();
            $d[$field] = false;
            $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $d));
        }
        $d = $this->consentInput();
        $d['country'] = 'ZA';
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $d));
        $this->assertDatabaseCount('copy_consents', 0);
        Copy::activate($this->copyMember, $this->subId, $this->consentInput());
        Copy::activate($this->copyMember, $this->subId, $this->consentInput());
        $this->assertDatabaseCount('copy_consents', 1);
    }

    public function test_stale_connection_and_compliance_block_activation(): void
    {
        $this->sandbox(false);
        DB::table('copy_accounts')->where('id', $this->accountId)->update(['heartbeat_at' => now()->subMinutes(2)]);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
        Copy::sandboxHeartbeat($this->copyAdmin, $this->accountId, $this->snapshot());
        DB::table('copy_brokers')->where('id', $this->brokerId)->update(['compliance_approved' => false]);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
    }

    public function test_credential_encryption_and_no_secret_or_full_account_in_html_or_audits(): void
    {
        $this->sandbox();
        $b = DB::table('copy_brokers')->where('id', $this->brokerId)->first();
        $a = DB::table('copy_accounts')->where('id', $this->accountId)->first();
        $this->assertSame('sandbox-api-token-do-not-render', Crypt::decryptString($b->api_secret_encrypted));
        $this->assertNotSame('SANDBOX-FOLLOWER-ACCOUNT', $a->account_reference_encrypted);
        $admin = $this->actingAs($this->copyAdmin)->get(route('admin.copy-trading'));
        $admin->assertOk()->assertDontSee('sandbox-api-token-do-not-render')->assertDontSee('SANDBOX-MASTER-ACCOUNT')->assertDontSee('SANDBOX-FOLLOWER-ACCOUNT');
        $this->actingAs($this->copyMember)->get(route('member.copy-trading'))->assertOk()->assertDontSee('sandbox-api-token-do-not-render')->assertDontSee('SANDBOX-FOLLOWER-ACCOUNT');
        $audit = DB::table('copy_audits')->get()->toJson();
        $this->assertStringNotContainsString('sandbox-api-token-do-not-render', $audit);
        $this->assertStringNotContainsString('SANDBOX-FOLLOWER-ACCOUNT', $audit);
    }

    public function test_member_cannot_configure_broker_verify_or_operate_other_accounts(): void
    {
        $this->sandbox();
        $other = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->actingAs($this->copyMember)->get(route('admin.copy-trading'))->assertForbidden();
        $this->actingAs($this->copyMember)->post(route('admin.copy-trading.controls'), ['enabled' => true, 'mandatory_ib' => false, 'emergency_paused' => false])->assertForbidden();
        $this->actingAs($other)->post(route('member.copy-trading.stop', $this->subId))->assertForbidden();
        $this->failClosed(fn () => Copy::connect($other, $this->subId));
        $this->actingAs($other)->get(route('member.copy-trading'))->assertOk()->assertDontSee('Reference #'.$this->accountId);
    }

    public function test_member_stop_works_when_global_off_expired_and_blocked(): void
    {
        $this->sandbox();
        Settings::settings($this->copyAdmin, false, true, true);
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['expires_at' => now()->subDay()]);
        $this->copyMember->update(['is_blocked' => true]);
        $this->actingAs($this->copyMember)->post(route('member.copy-trading.stop', $this->subId))->assertRedirect();
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'stopped']);
    }

    public function test_native_adapter_never_claims_connection_and_sandbox_refuses_production(): void
    {
        $this->sandbox(false);
        DB::table('copy_brokers')->where('id', $this->brokerId)->update(['adapter_key' => 'unavailable_native']);
        $this->failClosed(fn () => Copy::connect($this->copyMember, $this->subId));
        $registry = new CopyTradingAdapterRegistry;
        $this->assertFalse($registry->adapter((object) ['adapter_key' => 'unavailable_native'])->ready());
        $this->app->instance('env', 'production');
        $this->failClosed(fn () => $registry->adapter((object) ['adapter_key' => 'sandbox_mt5']));
    }

    public function test_unsafe_referral_urls_and_evidence_sources_are_rejected(): void
    {
        $this->sandbox(false);
        foreach (['javascript:alert(1)', 'http://www.exness.com/', 'https://exness.com.evil.test/', 'https://user:password@exness.com/', 'https://127.0.0.1/'] as $url) {
            $d = $this->brokerInput();
            $d['referral_url'] = $url;
            $this->failClosed(fn () => Settings::broker($this->copyAdmin, $this->brokerId, $d));
        }
        $d = $this->evidenceInput();
        $d['source_url'] = 'https://evil.test/';
        $this->failClosed(fn () => Copy::evidence($this->copyAdmin, $this->accountId, $d));
    }

    public function test_credentials_are_not_flashed_on_validation_errors(): void
    {
        $this->sandbox(false);
        $data = $this->brokerInput();
        $data['name'] = '';
        $data['api_token'] = 'never-flash-this-token';
        $response = $this->actingAs($this->copyAdmin)->from(route('admin.copy-trading'))->post(route('admin.copy-trading.broker', $this->brokerId), $data);
        $response->assertRedirect()->assertSessionHasErrors('name');
        $this->assertStringNotContainsString('never-flash-this-token', json_encode(session()->all()));
    }

    public function test_account_reference_cannot_be_claimed_by_another_member(): void
    {
        $this->sandbox(false);
        $other = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->failClosed(fn () => Copy::account($other, $this->brokerId, ['account_reference' => 'SANDBOX-FOLLOWER-ACCOUNT', 'account_type' => 'standard']));
    }

    public function test_review_expiry_and_account_type_are_not_member_controlled(): void
    {
        $this->sandbox(false);
        $d = $this->evidenceInput();
        $d['expires_at'] = now()->addDays(31)->toDateTimeString();
        $this->failClosed(fn () => Copy::evidence($this->copyAdmin, $this->accountId, $d));
        DB::table('copy_verifications')->where('account_id', $this->accountId)->update(['account_type' => 'cent']);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
    }

    public function test_csrf_is_enforced_for_admin_and_member_posts(): void
    {
        $this->sandbox();
        $this->app->instance('env', 'local');
        $this->actingAs($this->copyMember)->post(route('member.copy-trading.stop', $this->subId))->assertStatus(419);
        $this->actingAs($this->copyAdmin)->post(route('admin.copy-trading.controls'), ['enabled' => true, 'mandatory_ib' => false, 'emergency_paused' => false])->assertStatus(419);
    }

    public function test_additional_brokers_and_master_switching_preserve_history(): void
    {
        $this->sandbox(false);
        $d = $this->brokerInput();
        $d['code'] = 'additional-broker';
        $d['name'] = 'Additional Sandbox Broker';
        $new = Settings::broker($this->copyAdmin, null, $d);
        $this->actingAs($this->copyMember)->get(route('member.copy-trading'))->assertOk()->assertSee('Additional Sandbox Broker');
        $other = Settings::master($this->copyAdmin, $new, ['name' => 'Other Sandbox', 'account_reference' => 'OTHER-SANDBOX-MASTER', 'strategy_id' => 'SANDBOX-OTHER', 'account_type' => 'standard', 'lot_units' => '1', 'enabled' => true]);
        $this->failClosed(fn () => Copy::prepare($this->copyMember, $this->accountId, $other, $this->riskInput()));
        Settings::masterEnabled($this->copyAdmin, $this->masterId, false);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
    }

    public function test_global_off_blocks_new_activation_without_removing_consent_history(): void
    {
        $this->sandbox(false);
        Settings::settings($this->copyAdmin, false, true, false);
        $this->failClosed(fn () => Copy::activate($this->copyMember, $this->subId, $this->consentInput()));
        $this->assertDatabaseCount('copy_consents', 0);
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'connected']);
    }

    public function test_rendered_sandbox_pages_for_optional_responsive_capture(): void
    {
        $this->sandbox();
        $dir = getenv('COPY_TRADING_SCREENSHOTS_DIR');
        $admin = $this->actingAs($this->copyAdmin)->get(route('admin.copy-trading'));
        $admin->assertOk();
        $member = $this->actingAs($this->copyMember)->get(route('member.copy-trading'));
        $member->assertOk();
        $dash = $this->get(route('member.dashboard'));
        $dash->assertOk()->assertSee('Multi-Broker Copy Trading');
        if ($dir) {
            if (! is_dir($dir)) {
                mkdir($dir, 0700, true);
            }file_put_contents($dir.'/admin.html', $admin->getContent());
            file_put_contents($dir.'/member.html', $member->getContent());
            file_put_contents($dir.'/dashboard.html', $dash->getContent());
        }
    }
}
