<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Mt5BetaAccess;
use App\Services\Mt5LiveService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FinancialSeedState;
use Tests\TestCase;

final class Mt5LiveBridgeTest extends TestCase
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

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'status' => 'active', 'is_blocked' => false]);
    }

    private function account(string $name = 'Read-only Test'): object
    {
        $id = DB::table('mt5_accounts')->insertGetId(['display_name' => $name, 'login_encrypted' => Crypt::encryptString('123456789'), 'password_encrypted' => Crypt::encryptString('INVESTOR-SECRET'), 'broker_server' => 'Broker-Demo', 'connector_id' => (string) Str::uuid(), 'connector_secret_encrypted' => Crypt::encryptString(str_repeat('a', 64)), 'display_fields' => json_encode(Mt5LiveService::allFields()), 'visibility' => 'public', 'desired_connected' => true, 'refresh_seconds' => 5, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('mt5_accounts')->find($id);
    }

    private function payload(): array
    {
        $data = ['sequence' => 1, 'revision' => 1, 'read_only' => true, 'trade_allowed' => false, 'login_digest' => hash('sha256', '123456789'), 'server_digest' => hash('sha256', 'Broker-Demo'), 'captured_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'currency' => 'USD', 'positions' => [], 'history' => []];
        foreach (array_diff(Mt5LiveService::FIELDS, ['positions', 'history']) as $field) {
            $data[$field] = '12.34000000';
        }

        return $data;
    }

    private function signed(object $account, string $endpoint, array $body, ?string $nonce = null, ?int $time = null, bool $https = true, ?string $signature = null): TestResponse
    {
        $content = json_encode($body);
        $nonce ??= bin2hex(random_bytes(32));
        $time ??= now()->timestamp;
        $path = '/api/mt5-bridge/'.$endpoint;
        $canonical = implode("\n", ['POST', $path, (string) $time, $nonce, hash('sha256', $content)]);

        return $this->call('POST', ($https ? 'https' : 'http').'://localhost'.$path, [], [], [], ['HTTPS' => $https ? 'on' : 'off', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_MT5_KEY' => $account->connector_id, 'HTTP_X_MT5_TIME' => (string) $time, 'HTTP_X_MT5_NONCE' => $nonce, 'HTTP_X_MT5_SIGNATURE' => $signature ?? hash_hmac('sha256', $canonical, str_repeat('a', 64))], $content);
    }

    public function test_admin_permissions_encryption_masking_default_off_and_audits(): void
    {
        $this->get(route('admin.mt5-live'))->assertRedirect();
        $member = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->actingAs($member)->get(route('admin.mt5-live'))->assertForbidden();
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.mt5-live.create'), ['display_name' => 'Owner account', 'login_number' => '123456789', 'investor_password' => 'INVESTOR-SECRET', 'broker_server' => 'Broker-Demo', 'visibility' => 'hidden', 'refresh_seconds' => 15, 'display_fields' => ['balance']])->assertSessionHasNoErrors();
        $account = DB::table('mt5_accounts')->sole();
        $this->assertSame('INVESTOR-SECRET', Crypt::decryptString($account->password_encrypted));
        $this->assertStringNotContainsString('INVESTOR-SECRET', $account->password_encrypted);
        $this->assertSame('123456789', Crypt::decryptString($account->login_encrypted));
        $this->assertFalse($account->desired_connected);
        $this->assertDatabaseHas('mt5_display_settings', ['id' => 1, 'enabled' => false]);
        $this->get(route('admin.mt5-live'))->assertOk()->assertDontSee('INVESTOR-SECRET')->assertDontSee('123456789');
        $this->getJson(route('admin.mt5-live.status'))->assertOk()->assertJsonPath('accounts.0.status', 'disconnected')->assertDontSee('INVESTOR-SECRET')->assertDontSee('123456789');
        $this->assertDatabaseHas('mt5_admin_audits', ['action' => 'account_created', 'actor_id' => $admin->id]);
        $this->post(route('admin.mt5-live.save', $account->id), ['display_name' => 'Owner account', 'broker_server' => 'Broker-Demo', 'visibility' => 'public', 'refresh_seconds' => 1])->assertSessionHasErrors('refresh_seconds');
        $base = ['display_name' => 'Owner account', 'broker_server' => 'Broker-Demo', 'visibility' => 'hidden', 'refresh_seconds' => 15];
        $this->post(route('admin.mt5-live.save', $account->id), $base + ['login_number' => '0'])->assertSessionHasErrors('login_number');
        $this->post(route('admin.mt5-live.save', $account->id), $base + ['investor_password' => '  secret with spaces  '])->assertSessionHasNoErrors();
        $this->assertSame('  secret with spaces  ', Crypt::decryptString(DB::table('mt5_accounts')->find($account->id)->password_encrypted));
        $admin->forceFill(['is_blocked' => true])->save();
        $this->get(route('admin.mt5-live'))->assertForbidden();
    }

    public function test_authenticated_control_snapshot_replay_sequence_and_no_secret_leak_or_financial_writes(): void
    {
        $account = $this->account();
        $member = User::factory()->create(['role' => 'member', 'available_balance' => '123.45000000', 'lifetime_income' => '7.89000000']);
        $memberBefore = DB::table('users')->where('id', $member->id)->first();
        $financial = DB::table('financial_ledger')->orderBy('id')->get()->toJson();
        $this->signed($account, 'control', [])->assertOk()->assertJsonPath('investor_password', 'INVESTOR-SECRET');
        $nonce = bin2hex(random_bytes(32));
        $this->signed($account, 'snapshot', $this->payload(), $nonce)->assertOk();
        $this->signed($account, 'snapshot', $this->payload(), $nonce)->assertStatus(409);
        $this->signed($account, 'snapshot', $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('mt5_snapshots', 1);
        DB::table('mt5_display_settings')->where('id', 1)->update(['enabled' => true, 'selected_account_id' => $account->id]);
        $this->getJson(route('mt5-live.data'))->assertOk()->assertJsonPath('status', 'connected')->assertJsonPath('data.balance', '12.34000000')->assertDontSee('INVESTOR-SECRET')->assertDontSee('123456789')->assertDontSee(str_repeat('a', 64));
        $this->assertSame($financial, DB::table('financial_ledger')->orderBy('id')->get()->toJson());
        $this->assertEquals($memberBefore, DB::table('users')->where('id', $member->id)->first());
        foreach (['member_deposit_requests', 'withdrawal_requests', 'staking_positions', 'staking_profit_statements', 'generation_member_allocations', 'magic_income_entitlements'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->travel(16)->seconds();
        $this->getJson(route('mt5-live.data'))->assertJsonPath('status', 'stale')->assertJsonPath('cached', true);
    }

    public function test_https_signature_timestamp_identity_rotation_and_unsafe_sessions_fail_closed(): void
    {
        $account = $this->account();
        $this->signed($account, 'control', [], https: false)->assertStatus(400);
        $this->signed($account, 'control', [], signature: str_repeat('0', 64))->assertUnauthorized();
        $this->signed($account, 'control', [], time: now()->timestamp - 61)->assertUnauthorized();
        $this->signed($account, 'snapshot', array_replace($this->payload(), ['trade_allowed' => true]))->assertUnprocessable();
        $this->signed($account, 'snapshot', array_replace($this->payload(), ['login_digest' => str_repeat('0', 64)]))->assertUnprocessable();
        $this->signed($account, 'snapshot', array_replace($this->payload(), ['revision' => 99]))->assertStatus(409);
        $this->signed($account, 'snapshot', array_replace($this->payload(), ['captured_at' => now()->addMinute()->utc()->format('Y-m-d\TH:i:s\Z')]))->assertUnprocessable();
        $this->signed($account, 'failure', ['reason' => 'unsafe_account'])->assertOk();
        $this->assertDatabaseHas('mt5_accounts', ['id' => $account->id, 'desired_connected' => false, 'read_only_verified_at' => null]);
        $this->signed($account, 'snapshot', $this->payload())->assertStatus(409);
        DB::table('mt5_accounts')->where('id', $account->id)->update(['connector_id' => (string) Str::uuid()]);
        $this->signed($account, 'control', [])->assertUnauthorized();
        $this->assertDatabaseCount('mt5_snapshots', 0);
    }

    public function test_switching_visibility_field_controls_and_stale_captured_data(): void
    {
        $first = $this->account('First');
        $second = $this->account('Second');
        $this->signed($first, 'snapshot', $this->payload())->assertOk();
        $old = array_replace($this->payload(), ['balance' => '99.00000000', 'captured_at' => now()->subSeconds(30)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $this->signed($second, 'snapshot', $old)->assertOk();
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.mt5-live.select'), ['enabled' => 1, 'selected_account_id' => $first->id])->assertSessionHasNoErrors();
        $this->getJson(route('mt5-live.data'))->assertJsonPath('display_name', 'First');
        $this->post(route('admin.mt5-live.select'), ['enabled' => 1, 'selected_account_id' => $second->id])->assertSessionHasNoErrors();
        DB::table('mt5_accounts')->where('id', $second->id)->update(['display_fields' => json_encode(['balance'])]);
        $response = $this->getJson(route('mt5-live.data'))->assertJsonPath('display_name', 'Second')->assertJsonPath('status', 'stale')->assertJsonPath('data.balance', '99.00000000');
        $this->assertSame(['balance' => '99.00000000'], $response->json('data'));
        DB::table('mt5_accounts')->where('id', $second->id)->update(['visibility' => 'hidden']);
        $this->getJson(route('mt5-live.data'))->assertNotFound();
        DB::table('mt5_accounts')->where('id', $second->id)->update(['visibility' => 'members']);
        auth()->logout();
        $this->getJson(route('mt5-live.data'))->assertForbidden();
        $member = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->actingAs($member)->get(route('mt5-live'))->assertOk()->assertSee('MT5 Trading Display');
        $member->forceFill(['is_blocked' => true])->save();
        $this->getJson(route('mt5-live.data'))->assertForbidden();
        DB::table('mt5_display_settings')->where('id', 1)->update(['enabled' => false]);
        $this->getJson(route('mt5-live.data'))->assertNotFound();
    }

    public function test_connection_requires_live_test_and_settings_change_invalidates_old_data(): void
    {
        $account = $this->account();
        DB::table('mt5_accounts')->where('id', $account->id)->update(['desired_connected' => false]);
        $this->actingAs($this->admin())->post(route('admin.mt5-live.control', $account->id), ['action' => 'connect'])->assertRedirect(route('admin.mt5-live'))->assertSessionHasErrors('mt5');
        $this->post(route('admin.mt5-live.control', $account->id), ['action' => 'test'])->assertSessionHasNoErrors();
        $this->signed($account, 'snapshot', $this->payload())->assertOk();
        $this->post(route('admin.mt5-live.control', $account->id), ['action' => 'connect'])->assertSessionHasNoErrors();
        $this->post(route('admin.mt5-live.control', $account->id), ['action' => 'disconnect'])->assertSessionHasNoErrors();
        $this->signed($account, 'control', [])->assertOk()->assertJsonPath('requested', false)->assertJsonMissingPath('investor_password');
        $this->post(route('admin.mt5-live.save', $account->id), ['display_name' => 'Changed', 'login_number' => '987654321', 'investor_password' => 'NEW-SECRET', 'broker_server' => 'Broker-New', 'visibility' => 'hidden', 'refresh_seconds' => 30])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('mt5_snapshots', 0);
        $this->assertDatabaseHas('mt5_accounts', ['id' => $account->id, 'revision' => 2, 'read_only_verified_at' => null]);
        $this->travel(121)->seconds();
        $this->post(route('admin.mt5-live.control', $account->id), ['action' => 'test'])->assertSessionHasNoErrors();
        $this->travel(121)->seconds();
        $this->signed($account, 'control', [])->assertJsonPath('requested', false);
    }

    public function test_owner_provisioning_writes_only_a_private_file_and_revokes_the_old_connector(): void
    {
        $account = $this->account();
        $owner = $this->admin();
        config(['app.url' => 'https://beta.example.test']);
        $file = sys_get_temp_dir().'/mt5-test-'.Str::uuid().'.json';
        try {
            $this->artisan('mt5:provision', ['account' => $account->id, '--owner-id' => $owner->id, '--output' => $file])->assertSuccessful();
            $data = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('https://beta.example.test', $data['origin']);
            $this->assertArrayNotHasKey('investor_password', $data);
            $this->assertSame(0600, fileperms($file) & 0777);
            $stored = DB::table('mt5_accounts')->find($account->id);
            $this->assertNotSame($account->connector_id, $stored->connector_id);
            $this->assertSame($data['secret'], Crypt::decryptString($stored->connector_secret_encrypted));
            $this->assertFalse($stored->desired_connected);
            $this->signed($account, 'control', [])->assertUnauthorized();
            $this->artisan('mt5:provision', ['account' => $account->id, '--owner-id' => $owner->id, '--output' => $file])->assertFailed();
            $this->app->detectEnvironment(fn () => 'production');
            config(['app.release_stage' => 'production']);
            $this->artisan('mt5:provision', ['account' => $account->id, '--owner-id' => $owner->id, '--output' => $file.'-other'])->assertFailed();
            $this->artisan('mt5:provision', ['account' => $account->id, '--owner-id' => $owner->id, '--output' => $file.'-other', '--production-approved' => true])->assertFailed();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function test_admin_csrf_and_password_flash_protection_and_bridge_rate_limit(): void
    {
        $account = $this->account();
        $this->actingAs($this->admin());
        try {
            $this->app->detectEnvironment(fn () => 'local');
            $this->post(route('admin.mt5-live.select'), ['enabled' => 1])->assertStatus(419);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
        $this->post(route('admin.mt5-live.create'), ['login_number' => '123456789', 'investor_password' => 'TOP-SECRET'])->assertSessionHasErrors('display_name');
        $this->assertArrayNotHasKey('investor_password', session()->getOldInput());
        $this->assertArrayNotHasKey('login_number', session()->getOldInput());
        for ($i = 0; $i < 120; $i++) {
            $this->signed($account, 'control', [])->assertOk();
        }
        $this->signed($account, 'control', [])->assertStatus(429);
    }

    public function test_untrusted_forwarded_https_and_unsanitized_payloads_are_rejected(): void
    {
        $account = $this->account();
        $this->withHeader('X-Forwarded-Proto', 'https');
        $this->signed($account, 'control', [], https: false)->assertStatus(400);
        $bad = $this->payload();
        $bad['positions'] = [['ticket' => '1', 'symbol' => 'EURUSD', 'direction' => 'buy', 'lot_size' => '1', 'open_price' => '1', 'current_price' => '1', 'stop_loss' => '0', 'take_profit' => '0', 'profit' => '0', 'password' => 'MUST-NOT-BE-STORED']];
        $this->signed($account, 'snapshot', $bad)->assertUnprocessable();
        $bad = array_replace($this->payload(), ['balance' => 'NaN']);
        $this->signed($account, 'snapshot', $bad)->assertUnprocessable();
        $this->assertDatabaseCount('mt5_snapshots', 0);
        $this->signed($account, 'snapshot', array_replace($this->payload(), ['account_login' => '123456789', 'password' => 'ROOT-SECRET']))->assertOk();
        $stored = DB::table('mt5_snapshots')->sole()->payload;
        $this->assertStringNotContainsString('ROOT-SECRET', $stored);
        $this->assertStringNotContainsString('account_login', $stored);
    }

    public function test_position_columns_are_filtered_individually_on_the_server(): void
    {
        $account = $this->account();
        $payload = $this->payload();
        $payload['positions'] = [['ticket' => '1', 'symbol' => 'EURUSD', 'direction' => 'buy', 'lot_size' => '1', 'open_price' => '1.1', 'current_price' => '1.2', 'stop_loss' => '1', 'take_profit' => '2', 'profit' => '0.1']];
        $this->signed($account, 'snapshot', $payload)->assertOk();
        DB::table('mt5_accounts')->where('id', $account->id)->update(['display_fields' => json_encode(['positions', 'positions_symbol', 'positions_direction'])]);
        DB::table('mt5_display_settings')->where('id', 1)->update(['enabled' => true, 'selected_account_id' => $account->id]);
        $data = $this->getJson(route('mt5-live.data'))->assertOk()->json('data');
        $this->assertSame(['positions' => [['symbol' => 'EURUSD', 'direction' => 'buy']]], $data);
    }

    public function test_unready_controls_return_actionable_feedback_without_enabling_the_connection(): void
    {
        $account = $this->account();
        DB::table('mt5_accounts')->where('id', $account->id)->update(['desired_connected' => false, 'connector_id' => null]);
        $url = route('admin.mt5-live.control', $account->id);
        $this->actingAs($this->admin())->post($url, ['action' => 'test'])->assertRedirect(route('admin.mt5-live'))->assertSessionHasErrors('mt5');
        $this->assertStringContainsString('Provision the Windows bridge first.', session('errors')->first('mt5'));
        $this->post($url, ['action' => 'connect'])->assertRedirect(route('admin.mt5-live'))->assertSessionHasErrors('mt5');
        $this->assertStringContainsString('No verified MT5 connection yet.', session('errors')->first('mt5'));
        $this->get(route('admin.mt5-live'))->assertOk()->assertSee('First start the Windows bridge');
        $this->assertDatabaseHas('mt5_accounts', ['id' => $account->id, 'desired_connected' => false, 'read_only_verified_at' => null]);
        $this->assertDatabaseCount('mt5_admin_audits', 0);
    }

    public function test_only_explicit_trusted_tls_proxy_passes_to_authentication_and_diagnostics_are_beta_only(): void
    {
        $server = ['REMOTE_ADDR' => '10.20.30.40', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        $uri = 'http://lumiflowon-beta.onrender.com/api/mt5-bridge/control';
        $this->call('POST', $uri, [], [], [], $server, '{}')->assertStatus(400)->assertHeaderMissing('X-MT5-Beta-Observed-Peer');
        config(['mt5.beta_tls_diagnostics' => true]);
        $this->call('POST', $uri, [], [], [], $server, '{}')->assertStatus(400)->assertHeaderMissing('X-MT5-Beta-Observed-Peer');
        $gate = \Mockery::mock(new Mt5BetaAccess);
        $gate->shouldReceive('allowed')->andReturn(true);
        $this->instance(Mt5BetaAccess::class, $gate);
        $this->call('POST', $uri, [], [], [], $server, '{}')->assertStatus(400)->assertHeader('X-MT5-Beta-Observed-Peer', '10.20.30.40');
        config(['mt5.beta_tls_diagnostics' => false, 'mt5.trusted_proxy_cidrs' => ['10.20.30.40/32']]);
        $this->call('POST', $uri, [], [], [], $server, '{}')->assertUnauthorized()->assertHeaderMissing('X-MT5-Beta-Observed-Peer');
        $this->call('POST', $uri, [], [], [], array_replace($server, ['REMOTE_ADDR' => '10.20.30.41']), '{}')->assertStatus(400);
        $this->assertDatabaseCount('mt5_bridge_nonces', 0);
    }
}
