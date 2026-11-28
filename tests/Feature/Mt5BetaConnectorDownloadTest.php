<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Mt5BetaAccess;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\FinancialSeedState;
use Tests\TestCase;

final class Mt5BetaConnectorDownloadTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        FinancialSeedState::captureIfNeeded();
    }

    protected function afterTruncatingDatabase(): void
    {
        FinancialSeedState::restoreOrCapture();
    }

    private function account(): int
    {
        return DB::table('mt5_accounts')->insertGetId(['display_name' => 'Disposable Beta Test', 'login_encrypted' => Crypt::encryptString('123456789'), 'password_encrypted' => Crypt::encryptString('TEST-ONLY-INVESTOR'), 'broker_server' => 'Broker-Demo', 'display_fields' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_beta_identity_guard_rejects_live_resource_origin_or_stage(): void
    {
        $good = ['srv-dbfhk8avcj2c7386lg5g', 'beta', 'https://lumiflowon-beta.onrender.com', 'pgsql', 'dpg-dbfg8n7avr4c73e23vog-a'];
        $this->assertTrue(Mt5BetaAccess::matches(...$good));
        foreach ([0 => 'srv-db05ocad0e5s73a77rb0', 1 => 'production', 2 => 'https://www.lumiflowon.com', 3 => 'sqlite', 4 => 'dpg-db061ugu01pc7390ooig-a'] as $index => $bad) {
            $copy = $good;
            $copy[$index] = $bad;
            $this->assertFalse(Mt5BetaAccess::matches(...$copy));
        }
    }

    public function test_only_active_admin_in_beta_can_download_and_confirmation_is_required(): void
    {
        $id = $this->account();
        $url = route('admin.mt5-live.beta-download', $id);
        $this->post($url)->assertRedirect();
        $member = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->actingAs($member)->post($url)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin)->post($url)->assertNotFound();
        $this->get(route('admin.mt5-live'))->assertDontSee('name="download_key"', false);
        $gate = \Mockery::mock(new Mt5BetaAccess);
        $gate->shouldReceive('allowed')->andReturn(true);
        $this->instance(Mt5BetaAccess::class, $gate);
        $this->post($url)->assertSessionHasErrors(['replace_connector_confirmed', 'download_key']);
        $this->assertNull(DB::table('mt5_accounts')->find($id)->connector_id);
        try {
            $this->app->detectEnvironment(fn () => 'local');
            $this->post($url)->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
        $admin->forceFill(['is_blocked' => true])->save();
        $this->post($url)->assertForbidden();
    }

    public function test_download_is_private_authorized_provisioning_and_replayed_submission_does_not_rotate_again(): void
    {
        $id = $this->account();
        $gate = \Mockery::mock(new Mt5BetaAccess);
        $gate->shouldReceive('allowed')->andReturn(true);
        $this->instance(Mt5BetaAccess::class, $gate);
        config(['app.url' => 'https://lumiflowon-beta.onrender.com']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin)->get(route('admin.mt5-live'))->assertOk()->assertSee('Download Private Beta Connector JSON')->assertDontSee('TEST-ONLY-INVESTOR')->assertDontSee('123456789');
        $key = session()->get('mt5_beta_download_'.$id);
        $payload = ['download_key' => $key, 'replace_connector_confirmed' => '1'];
        $url = route('admin.mt5-live.beta-download', $id);
        $before = DB::table('financial_ledger')->get()->toJson();
        $response = $this->post($url, $payload)->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $data = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['origin', 'connector_id', 'secret', 'terminal_path'], array_keys($data));
        $this->assertSame('https://lumiflowon-beta.onrender.com', $data['origin']);
        $account = DB::table('mt5_accounts')->find($id);
        $this->assertSame($account->connector_id, $data['connector_id']);
        $this->assertSame(hash('sha256', Crypt::decryptString($account->connector_secret_encrypted)), hash('sha256', $data['secret']));
        $this->assertFalse($account->desired_connected);
        $this->post($url, $payload)->assertStatus(409);
        $this->assertSame($account->connector_id, DB::table('mt5_accounts')->find($id)->connector_id);
        $this->get(route('admin.mt5-live'))->assertOk()->assertDontSee($data['secret']);
        $this->assertDatabaseCount('mt5_admin_audits', 1);
        $this->assertDatabaseHas('mt5_display_settings', ['id' => 1, 'enabled' => false, 'selected_account_id' => null]);
        $this->assertSame($before, DB::table('financial_ledger')->get()->toJson());
        $this->assertDatabaseCount('staking_positions', 0);
        $this->assertDatabaseCount('member_deposit_requests', 0);
        $this->assertDatabaseCount('withdrawal_requests', 0);
    }
}
