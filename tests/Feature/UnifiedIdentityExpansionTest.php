<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class UnifiedIdentityExpansionTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_05_052853_create_unified_identity_expansion_tables.php');
    }

    private function legacySnapshot(): string
    {
        $data = [];
        foreach (Schema::getTableListing() as $table) {
            if (! str_starts_with(basename(str_replace('.', '/', $table)), 'identity_')) {
                $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row))->all();
                sort($rows);
                $data[$table] = $rows;
            }
        }
        ksort($data);

        return hash('sha256', json_encode($data));
    }

    public function test_auth_providers_and_all_new_controls_are_off_without_affecting_existing_login(): void
    {
        $this->assertFalse(config('unified_identity.sso_enabled'));
        $this->assertFalse(config('unified_identity.registration_enabled'));
        $g = DB::table('identity_controls')->where('id', 1)->first();
        foreach (['common_registration', 'sso', 'lumiflowon_registration', 'playdex_registration', 'playdex_points', 'inventory_approved'] as $flag) {
            $this->assertFalse((bool) $g->$flag);
        }
        $this->get('/oauth/authorize')->assertNotFound();
        $this->get('/.well-known/openid-configuration')->assertNotFound();
        $this->get('/login')->assertOk();
        $this->assertDatabaseCount('identity_members', 0);
    }

    public function test_additive_migration_up_down_does_not_modify_legacy_tables_or_records(): void
    {
        User::factory()->create(['available_balance' => '51.12345678']);
        $before = $this->legacySnapshot();
        $migration = $this->migration();
        $migration->down();
        $this->assertSame($before, $this->legacySnapshot());
        $this->get('/login')->assertOk();
        $migration->up();
        $this->assertSame($before, $this->legacySnapshot());
        $this->assertDatabaseCount('identity_members', 0);
    }

    public function test_rollback_refuses_to_destroy_populated_identity_history(): void
    {
        $user = User::factory()->create();
        DB::table('identity_members')->insert(['subject' => (string) Str::uuid(), 'user_id' => $user->id, 'public_member_id' => $user->username]);
        $before = $this->legacySnapshot();
        $refused = false;
        try {
            $this->migration()->down();
        } catch (\RuntimeException $error) {
            $refused = str_contains($error->getMessage(), 'Destructive rollback refused');
        }
        $this->assertTrue($refused);
        $this->assertDatabaseCount('identity_members', 1);
        $this->assertSame($before, $this->legacySnapshot());
    }

    public function test_a_mobile_value_cannot_be_recorded_as_verified_without_proof_timestamp(): void
    {
        $u = User::factory()->create();
        $this->expectException(QueryException::class);
        DB::table('identity_members')->insert(['subject' => (string) Str::uuid(), 'user_id' => $u->id, 'public_member_id' => $u->username, 'verified_mobile' => '+447700900123']);
    }

    public function test_same_local_user_cannot_acquire_a_second_global_subject(): void
    {
        $u = User::factory()->create();
        DB::table('identity_members')->insert(['subject' => (string) Str::uuid(), 'user_id' => $u->id, 'public_member_id' => $u->username]);
        $this->expectException(QueryException::class);
        DB::table('identity_members')->insert(['subject' => (string) Str::uuid(), 'user_id' => $u->id, 'public_member_id' => 'TX000001']);
    }
}
